<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

declare(strict_types=1);

namespace Tests\Unit;

use AbilitiesError;
use AbilitiesRegistry;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/../../scripts/ss_mcp_stats.php';

beforeEach(function () {
		date_default_timezone_set('UTC');
		mcp_unit_reset_state();
		mcp_exposure_map(true);
		$GLOBALS['config'] = ['cacti_version' => '1.2.31', 'base_path' => '/tmp'];
	});

it('script server emits expected metrics with exposure and audit counts', function () {
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token'   => true,
			'plugin_mcp_audit'   => true,
			'plugin_mcp_ability' => true,
		];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = function (string $sql, array $params) : array {
			if ($sql === 'SELECT id, exposed FROM plugin_mcp_ability') {
				return [
					['id' => 'cacti-get-clog', 'exposed' => 0],
					['id' => 'cacti-list-graphs', 'exposed' => 0],
				];
			}

			return [];
		};
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = function (string $sql, array $params) : int {
			if (str_contains($sql, 'FROM plugin_mcp_token')) {
				return 4;
			}

			if (str_contains($sql, 'started_at >= ?')) {
				return 27;
			}

			if (str_contains($sql, "outcome IN ('denied', 'rejected')")) {
				return 3;
			}

			return 0;
		};

		mcp_exposure_map(true);
		$line = ss_mcp_stats(1764160000);

		expect($line)->toBe('abilities_total:9 abilities_enabled:7 active_tokens:4 audit_events_24h:27 capability_blocks:3');
		expect($line)->toMatch('/^([a-z0-9_]+:(?:[0-9]+|U))( [a-z0-9_]+:(?:[0-9]+|U))*$/');
	});

it('script server returns unknown when tables or queries fail', function () {
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token' => false,
			'plugin_mcp_audit' => false,
		];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = function (string $sql, array $params) : array|false {
			if ($sql === 'SELECT id, exposed FROM plugin_mcp_ability') {
				return false;
			}

			return [];
		};

		mcp_exposure_map(true);
		$line = ss_mcp_stats(1764160000);

		expect($line)->toBe('abilities_total:9 abilities_enabled:U active_tokens:U audit_events_24h:U capability_blocks:U');

		$formatted = mcp_format_script_server_metrics(['abilities_total' => -1, 'active_tokens' => 2]);
		expect($formatted)->toBe('abilities_total:U abilities_enabled:U active_tokens:2 audit_events_24h:U capability_blocks:U');
	});

it('script server catches database exceptions and standalone cli returns unknown', function () {
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token' => true,
			'plugin_mcp_audit' => true,
		];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = function (string $sql, array $params) : never {
			throw new RuntimeException('database offline');
		};

		mcp_exposure_map(true);
		$line = ss_mcp_stats(1764160000);

		expect($line)->toBe('abilities_total:9 abilities_enabled:9 active_tokens:U audit_events_24h:U capability_blocks:U');

		// Run a temporary isolated copy outside any Cacti tree so fallback behavior
		// does not depend on whether this checkout lives under plugins/mcp.
		$isolatedRoot   = sys_get_temp_dir() . '/mcp-ss-iso-' . bin2hex(random_bytes(6));
		$isolatedScript = $isolatedRoot . '/a/b/scripts/ss_mcp_stats.php';
		mkdir(dirname($isolatedScript), 0700, true);
		copy(dirname(__DIR__, 2) . '/scripts/ss_mcp_stats.php', $isolatedScript);

		try {
			$output = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($isolatedScript)));
			expect($output)->toBe('abilities_total:U abilities_enabled:U active_tokens:U audit_events_24h:U capability_blocks:U');
		} finally {
			@unlink($isolatedScript);
			@rmdir($isolatedRoot . '/a/b/scripts');
			@rmdir($isolatedRoot . '/a/b');
			@rmdir($isolatedRoot . '/a');
			@rmdir($isolatedRoot);
		}
	});

it('aip filter and order bounds prevent pathological inputs', function () {
		$fields = mcp_device_filter_fields();

		// Oversized filter rejected cleanly
		try {
			mcp_filter_sql('hostname = "' . str_repeat('a', MCP_FILTER_MAX_LENGTH) . '"', $fields);
			$this->fail('Expected INVALID_FILTER for oversized filter');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('INVALID_FILTER');
		}

		// Excessive clause count rejected cleanly
		$tooManyClauses = implode(' AND ', array_fill(0, MCP_FILTER_MAX_CLAUSES + 1, 'disabled = false'));

		try {
			mcp_filter_sql($tooManyClauses, $fields);
			$this->fail('Expected INVALID_FILTER for excessive clause count');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('INVALID_FILTER');
		}

		// Long unclosed quoted string fails in O(N) without PCRE backtracking crash
		try {
			mcp_filter_sql('hostname = "' . str_repeat('a\\"', 1000), $fields);
			$this->fail('Expected INVALID_FILTER for unclosed quoted string');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('INVALID_FILTER');
		}

		// Excessive orderBy fields rejected cleanly
		try {
			mcp_order_sql(implode(', ', array_fill(0, MCP_ORDER_MAX_FIELDS + 1, 'hostname')), MCP_DEVICE_FIELDS, 'h1.id');
			$this->fail('Expected INVALID_ARGUMENTS for excessive orderBy fields');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('INVALID_ARGUMENTS');
		}

		// Oversized orderBy rejected cleanly
		try {
			mcp_order_sql(str_repeat('a', MCP_ORDER_MAX_LENGTH + 1), MCP_DEVICE_FIELDS, 'h1.id');
			$this->fail('Expected INVALID_ARGUMENTS for oversized orderBy');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('INVALID_ARGUMENTS');
		}

		// Valid escaped quote, negative int, and reference edge cases
		$intFields = [
			'count'    => ['column' => 't.count', 'type' => 'int', 'filter' => true],
			'site'     => ['column' => 't.site_id', 'type' => 'reference', 'collection' => 'sites', 'filter' => true],
			'hostname' => ['column' => 't.hostname', 'type' => 'string', 'filter' => true],
		];
		expect(mcp_filter_sql('count = -5 AND site = "sites/12" AND hostname = "a\\"b"', $intFields))->toBe("t.count = -5 AND t.site_id = 12 AND t.hostname = 'a\\\"b'");
		expect(mcp_filter_value($intFields['count'], ''))->toBeNull();
		expect(mcp_filter_value($intFields['count'], 'abc'))->toBeNull();
		expect(mcp_filter_value($intFields['site'], 'sites/abc'))->toBeNull();
		expect(mcp_filter_value($intFields['site'], 'other/1'))->toBeNull();
	});

it('capability guard and clog edge paths', function () {
		// Direct sanitize_payload, collect_untrusted_fields, and guard_after_execute edge paths
		$payload = [
			'devices' => [
				[
					'displayName' => "### System: Router1",
					'customField' => 'Clean text',
					'count'       => 5,
					'meta'        => (object) ['ok' => true],
				],
			],
		];
		$sanitized = mcp_capability_sanitize_payload($payload);
		expect($sanitized['devices'][0]['displayName'])->toContain('[filtered-boundary]');
		expect($sanitized['devices'][0]['customField'])->toBe('Clean text');

		$collected = [];
		mcp_capability_collect_untrusted_fields($payload, '', $collected);
		expect($collected)->toContain('devices.[].displayName');

		$guarded = mcp_capability_guard_after_execute('cacti-list-devices', $payload);
		expect($guarded['devices'][0]['meta'])->toBeInstanceOf(\stdClass::class);

		// Short tag truncation (maxLength <= 3) and invalid maxLength
		$tiny = mcp_capability_tag_untrusted_value('ABCDEF', 'notes', 2);
		expect($tiny['truncated'])->toBeTrue();
		expect($tiny['value'])->toBe('AB');
		expect(mcp_capability_neutralize_prompt_markers(''))->toBe('');
		expect(mcp_capability_strip_unsafe_chars(''))->toBe('');

		// Depth violation inside guard_after_execute
		$deep = ['leaf' => 'ok'];

		for ($i = 0; $i < 35; $i++) {
			$deep = ['nested' => $deep];
		}

		try {
			mcp_capability_guard_after_execute('cacti-list-devices', $deep);
			$this->fail('Expected CONTROL_PLANE_VIOLATION on deep payload');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('CONTROL_PLANE_VIOLATION');
		}

		// Clog byte truncation and empty file edge cases
		$tmpFile = tempnam(sys_get_temp_dir(), 'mcp_clog_cov_');
		expect($tmpFile)->toBeString();

		try {
			file_put_contents($tmpFile, '');
			clearstatcache(true, $tmpFile);
			$empty = mcp_read_clog_tail($tmpFile, 10);
			expect($empty)->toBe(['lines' => [], 'count' => 0, 'truncated' => false]);

			file_put_contents($tmpFile, "2026-11-26 10:00:00 - INFO first line here\r\n2026-11-26 10:00:30 - INFO middle line here\r\n\r\n2026-11-26 10:01:00 - ERROR second\r\n");
			clearstatcache(true, $tmpFile);
			$bounded = mcp_read_clog_tail($tmpFile, 10, 'ALL', '', 60);
			expect($bounded['truncated'])->toBeTrue();
			expect($bounded['count'])->toBe(1);
			expect($bounded['lines'][0])->toContain('second');

			$limited = mcp_read_clog_tail($tmpFile, 1, 'INFO', 'line');
			expect($limited['truncated'])->toBeTrue();
			expect($limited['count'])->toBe(1);
			expect($limited['lines'][0])->toContain('middle');
		} finally {
			@unlink($tmpFile);
		}

		// Invalid clog path fails with LOG_UNAVAILABLE
		try {
			mcp_read_clog_tail('http://example.invalid/cacti.log', 10);
			$this->fail('Expected LOG_UNAVAILABLE for stream URI path');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('LOG_UNAVAILABLE');
		}

		// Script server negative / non-numeric scalar handling and failing registry fallback
		$GLOBALS['mcp_unit_state']['tables'] = ['plugin_mcp_token' => true];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = fn () => 'not-a-number';
		expect(mcp_script_server_count('plugin_mcp_token', 'SELECT COUNT(*) FROM plugin_mcp_token'))->toBe('U');

		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = fn () => -5;
		expect(mcp_script_server_count('plugin_mcp_token', 'SELECT COUNT(*) FROM plugin_mcp_token'))->toBe('U');

		$failingRegistry = new class extends AbilitiesRegistry {
			public function all() : array {
				throw new RuntimeException('registry failure');
			}
		};
		expect(ss_mcp_stats(1764160000, $failingRegistry))->toBe('abilities_total:U abilities_enabled:U active_tokens:U audit_events_24h:U capability_blocks:U');
	});

it('redaction sanitization and registry utf8 boundaries', function () {
		// Secret redaction paths across PAT, Basic, Bearer, quoted, space-quoted, unquoted, URL userinfo, and max line cap
		$raw = "cmcp_pat_deadbeef0123 Basic dXNlcjpwYXNz Bearer tok_123 password=\"my secret\" "
			. "passphrase 'spaced secret' api_key=rawkey99 community public_comm "
			. 'https://admin:superpass@cacti.example/api';
		$redacted = mcp_redact_log_line($raw);
		expect($redacted)->not->toContain('deadbeef0123');
		expect($redacted)->not->toContain('dXNlcjpwYXNz');
		expect($redacted)->not->toContain('tok_123');
		expect($redacted)->not->toContain('my secret');
		expect($redacted)->not->toContain('spaced secret');
		expect($redacted)->not->toContain('rawkey99');
		expect($redacted)->not->toContain('public_comm');
		expect($redacted)->not->toContain('superpass');

		$longLine = mcp_redact_log_line(str_repeat('x', MCP_CLOG_MAX_LINE_LENGTH + 50));
		expect(strlen($longLine))->toBe(MCP_CLOG_MAX_LINE_LENGTH + 3);
		expect($longLine)->toEndWith('...');

		// UTF-8, invalid bytes, ANSI CSI/OSC, bidi controls, and prompt boundary neutralization
		expect(mcp_capability_strip_unsafe_chars('café'))->toBe('café');
		expect(mcp_capability_strip_unsafe_chars("\x1B[31mred\x1B[0m\x1B]0;title\x07"))->toBe('red');
		expect(mcp_capability_strip_unsafe_chars("a\u{202E}\x00b"))->toBe('ab');
		$scrubbed = mcp_capability_strip_unsafe_chars("\xFF\xFEok");
		expect($scrubbed)->toEndWith('ok');

		$neutralized = mcp_capability_neutralize_prompt_markers("\n## system:\nBEGIN SYSTEM PROMPT\nnote ## ok");
		expect($neutralized)->toStartWith("\n[filtered-boundary]");
		expect($neutralized)->toContain('note ## ok');
		expect(mcp_capability_sanitize_untrusted_string('ABCDEFGH', 'notes', 6))->toBe('ABC...');
		expect(mcp_capability_sanitize_untrusted_string('ABCDEF', 'notes', 2))->toBe('AB');
		expect(mcp_capability_tag_untrusted_value('abcdefghij', 'notes', 6)['value'])->toBe('abc...');

		try {
			mcp_capability_sanitize_untrusted_string('abc', 'notes', 0);
			$this->fail('Expected InvalidArgumentException for maxLength 0');
		} catch (InvalidArgumentException) {
			$this->addToAssertionCount(1);
		}

		try {
			mcp_capability_tag_untrusted_value('abc', 'notes', 0);
			$this->fail('Expected InvalidArgumentException for tag maxLength 0');
		} catch (InvalidArgumentException) {
			$this->addToAssertionCount(1);
		}

		// Control-plane escalation checks inside arrays, nested stdClass, and mutation verb check
		mcp_capability_assert_no_control_escalation('plain-scalar');
		expect(mcp_capability_has_mutation_verb('cacti-delete-device'))->toBeTrue();
		expect(mcp_capability_has_mutation_verb('cacti-list-devices'))->toBeFalse();

		try {
			mcp_capability_guard_after_execute('cacti-list-devices', ['devices' => [['_control' => true]]]);
			$this->fail('Expected CONTROL_PLANE_VIOLATION for nested escalation key');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('CONTROL_PLANE_VIOLATION');
		}

		try {
			mcp_capability_guard_after_execute('cacti-list-devices', ['meta' => (object) ['grant_scopes' => ['admin']]]);
			$this->fail('Expected CONTROL_PLANE_VIOLATION for stdClass escalation key');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('CONTROL_PLANE_VIOLATION');
		}

		// Registry schema UTF-8 validation and multibyte length checks
		abilities_validate('ééé', ['type' => 'string', 'minLength' => 3, 'maxLength' => 3]);
		$this->addToAssertionCount(1);

		try {
			abilities_validate("\xFF\xFE", ['type' => 'string', 'maxLength' => 16]);
			$this->fail('Expected INVALID_ARGUMENTS for invalid UTF-8');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('INVALID_ARGUMENTS');
		}
	});

it('aip and provider edge coverage', function () {
		$fields = mcp_device_filter_fields();

		// AIP-158 paging error and round-trip branches
		$token = mcp_page_token(25, 'fp1');
		expect(mcp_page((object) ['pageSize' => 0, 'pageToken' => $token], 'fp1'))->toBe(['size' => 50, 'offset' => 25]);

		foreach ([
			[(object) ['pageSize' => -1], 'INVALID_ARGUMENTS'],
			[(object) ['pageToken' => 'not-valid-token'], 'INVALID_PAGE_TOKEN'],
			[(object) ['pageToken' => $token], 'INVALID_PAGE_TOKEN'],
		] as [$args, $expectedReason]) {
			try {
				mcp_page($args, 'fp-mismatch');
				$this->fail('Expected ' . $expectedReason);
			} catch (AbilitiesError $error) {
				expect($error->reason)->toBe($expectedReason);
			}
		}

		// AIP-160 filter error branches and AIP-132 orderBy branches
		expect(mcp_filter_sql('   ', $fields))->toBe('');
		expect(mcp_order_sql('   ', MCP_DEVICE_FIELDS, 'h1.id'))->toBe('h1.id');
		expect(mcp_order_sql('hostname desc, displayName asc', MCP_DEVICE_FIELDS, 'h1.id'))->toBe('h1.hostname DESC, h1.description ASC');

		foreach ([
			'unknownField = "x"',
			'hostname = true',
			'disabled > true',
			'state = "INVALID_STATE"',
			'disabled = true disabled = false',
		] as $badFilter) {
			try {
				mcp_filter_sql($badFilter, $fields);
				$this->fail('Expected INVALID_FILTER for ' . $badFilter);
			} catch (AbilitiesError $error) {
				expect($error->reason)->toBe('INVALID_FILTER');
			}
		}

		try {
			mcp_order_sql('notAField desc', MCP_DEVICE_FIELDS, 'h1.id');
			$this->fail('Expected INVALID_ARGUMENTS for invalid orderBy field');
		} catch (AbilitiesError $error) {
			expect($error->reason)->toBe('INVALID_ARGUMENTS');
		}

		$schemaJson = mcp_schema_json([
			'type'       => 'object',
			'properties' => [],
			'items'      => ['type' => 'object', 'properties' => []],
		]);
		expect($schemaJson['properties'])->toBeInstanceOf(\stdClass::class);
		expect($schemaJson['items']['properties'])->toBeInstanceOf(\stdClass::class);

		// Provider helper edge paths: mcp_time, mcp_clog_path, mcp_plugin_file, mcp_query_page failure, and hook dispatch safety
		expect(mcp_time('0000-00-00 00:00:00'))->toBeNull();
		expect(mcp_time(1795694400))->toBe('2026-11-26T12:00:00Z');
		expect(mcp_time('not-a-timestamp'))->toBeNull();

		$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = '/var/log/cacti/cacti.log';
		expect(mcp_clog_path())->toBe('/var/log/cacti/cacti.log');
		unset($GLOBALS['mcp_unit_state']['settings']['path_cactilog']);
		expect(mcp_clog_path())->toBe('/tmp/log/cacti.log');
		expect(mcp_plugin_file('demo', 'setup.php'))->toBe('/tmp/plugins/demo/setup.php');

		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = fn () => false;

		try {
			mcp_query_page('id', 'host', '', 'id', ['size' => 10, 'offset' => 0], 'Host query failed');
			$this->fail('Expected RuntimeException on DB query failure');
		} catch (RuntimeException $error) {
			expect($error->getMessage())->toBe('Host query failed');
		}

		// Plugin hook dispatch skips disabled, reserved cacti namespace, path traversal, missing function, and catches throws
		$GLOBALS['mcp_unit_state']['enabled_plugins'] = [
			'disabled_plug' => false,
			'cacti'         => true,
			'trav_plug'     => true,
			'missing_fn'    => true,
			'throwing_plug' => true,
		];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = fn () => [
			['name' => 'disabled_plug', 'file' => 'setup.php', 'function' => 'nope'],
			['name' => 'cacti', 'file' => 'setup.php', 'function' => 'nope'],
			['name' => 'trav_plug', 'file' => '../evil.php', 'function' => 'nope'],
			['name' => 'missing_fn', 'file' => 'nonexistent.php', 'function' => 'mcp_missing_hook_fn_xyz'],
			['name' => 'throwing_plug', 'file' => 'nonexistent.php', 'function' => __NAMESPACE__ . '\\mcp_unit_throwing_hook_fn'],
		];

		if (!function_exists(__NAMESPACE__ . '\\mcp_unit_throwing_hook_fn')) {
			/**
			 * Test hook callback that throws to verify registration isolation.
			 *
			 * @param mixed $registrar Registrar argument.
			 * @return never
			 */
			function mcp_unit_throwing_hook_fn(mixed $registrar) : never {
				throw new RuntimeException('hook boom');
			}
		}

		$reg = new AbilitiesRegistry();
		mcp_dispatch_ability_hooks($reg);
		expect($GLOBALS['mcp_unit_state']['logs'])->toHaveCount(3);
	});
