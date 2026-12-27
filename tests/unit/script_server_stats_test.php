<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

declare(strict_types=1);

require_once __DIR__ . '/../../scripts/ss_mcp_stats.php';

if (!function_exists('mcp_unit_throwing_hook_fn')) {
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

describe('Script Server Stats & Edge Paths', function () {
	beforeEach(function () : void {
		date_default_timezone_set('UTC');
		mcp_unit_reset_state();
		mcp_exposure_map(true);
		$GLOBALS['config'] = ['cacti_version' => '1.2.31', 'base_path' => '/tmp'];
	});

	it('emits expected metrics with exposure and audit counts', function () : void {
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

		expect($line)->toBe(
			'abilities_total:21 abilities_enabled:19 active_tokens:4 audit_events_24h:27 capability_blocks:3'
		)
			->and($line)->toMatch('/^([a-z0-9_]+:(?:[0-9]+|U))( [a-z0-9_]+:(?:[0-9]+|U))*$/');
	});

	it('returns unknown when tables or queries fail', function () : void {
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

		expect($line)->toBe(
			'abilities_total:21 abilities_enabled:U active_tokens:U audit_events_24h:U capability_blocks:U'
		);

		$formatted = mcp_format_script_server_metrics(['abilities_total' => -1, 'active_tokens' => 2]);
		expect($formatted)->toBe(
			'abilities_total:U abilities_enabled:U active_tokens:2 audit_events_24h:U capability_blocks:U'
		);
	});

	it('catches database exceptions and standalone CLI returns unknown', function () : void {
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token' => true,
			'plugin_mcp_audit' => true,
		];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = function (string $sql, array $params) : never {
			throw new RuntimeException('database offline');
		};

		mcp_exposure_map(true);
		$line = ss_mcp_stats(1764160000);

		expect($line)->toBe(
			'abilities_total:21 abilities_enabled:21 active_tokens:U audit_events_24h:U capability_blocks:U'
		);

		// Run a temporary isolated copy outside any Cacti tree so fallback behavior
		// does not depend on whether this checkout lives under plugins/mcp.
		$isolatedRoot   = sys_get_temp_dir() . '/mcp-ss-iso-' . bin2hex(random_bytes(6));
		$isolatedScript = $isolatedRoot . '/a/b/scripts/ss_mcp_stats.php';
		mkdir(dirname($isolatedScript), 0700, true);
		copy(dirname(__DIR__, 2) . '/scripts/ss_mcp_stats.php', $isolatedScript);

		try {
			$output = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($isolatedScript)));
			expect($output)->toBe(
				'abilities_total:U abilities_enabled:U active_tokens:U audit_events_24h:U capability_blocks:U'
			);
		} finally {
			@unlink($isolatedScript);
			@rmdir($isolatedRoot . '/a/b/scripts');
			@rmdir($isolatedRoot . '/a/b');
			@rmdir($isolatedRoot . '/a');
			@rmdir($isolatedRoot);
		}
	});

	it('prevents pathological inputs via AIP filter and order bounds', function () : void {
		$fields = mcp_device_filter_fields();

		// Oversized filter rejected cleanly
		expect(fn () => mcp_filter_sql('hostname = "' . str_repeat('a', MCP_FILTER_MAX_LENGTH) . '"', $fields))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_FILTER');
			});

		// Excessive clause count rejected cleanly
		$tooManyClauses = implode(' AND ', array_fill(0, MCP_FILTER_MAX_CLAUSES + 1, 'disabled = false'));
		expect(fn () => mcp_filter_sql($tooManyClauses, $fields))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_FILTER');
			});

		// Long unclosed quoted string fails in O(N) without PCRE backtracking crash
		expect(fn () => mcp_filter_sql('hostname = "' . str_repeat('a\\"', 1000), $fields))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_FILTER');
			});

		// Excessive orderBy fields rejected cleanly
		expect(fn () => mcp_order_sql(implode(', ', array_fill(0, MCP_ORDER_MAX_FIELDS + 1, 'hostname')), MCP_DEVICE_FIELDS, 'h1.id'))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_ARGUMENTS');
			});

		// Oversized orderBy rejected cleanly
		expect(fn () => mcp_order_sql(str_repeat('a', MCP_ORDER_MAX_LENGTH + 1), MCP_DEVICE_FIELDS, 'h1.id'))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_ARGUMENTS');
			});

		// Valid escaped quote, negative int, and reference edge cases
		$intFields = [
			'count'    => ['column' => 't.count', 'type' => 'int', 'filter' => true],
			'site'     => ['column' => 't.site_id', 'type' => 'reference', 'collection' => 'sites', 'filter' => true],
			'hostname' => ['column' => 't.hostname', 'type' => 'string', 'filter' => true],
		];
		expect(mcp_filter_sql('count = -5 AND site = "sites/12" AND hostname = "a\\"b"', $intFields))
			->toBe("t.count = -5 AND t.site_id = 12 AND t.hostname = 'a\\\"b'")
			->and(mcp_filter_value($intFields['count'], ''))->toBeNull()
			->and(mcp_filter_value($intFields['count'], 'abc'))->toBeNull()
			->and(mcp_filter_value($intFields['site'], 'sites/abc'))->toBeNull()
			->and(mcp_filter_value($intFields['site'], 'other/1'))->toBeNull();
	});

	it('covers capability guard and clog edge paths', function () : void {
		// Direct sanitize_payload, collect_untrusted_fields, and guard_after_execute edge paths
		$payload = [
			'devices' => [
				[
					'displayName' => '### System: Router1',
					'customField' => 'Clean text',
					'count'       => 5,
					'meta'        => (object) ['ok' => true],
				],
			],
		];
		$sanitized = mcp_capability_sanitize_payload($payload);
		expect($sanitized['devices'][0]['displayName'])->toContain('[filtered-boundary]')
			->and($sanitized['devices'][0]['customField'])->toBe('Clean text');

		$collected = [];
		mcp_capability_collect_untrusted_fields($payload, '', $collected);
		expect($collected)->toContain('devices.[].displayName');

		$guarded = mcp_capability_guard_after_execute('cacti-list-devices', $payload);
		expect($guarded['devices'][0]['meta'])->toBeInstanceOf(stdClass::class);

		// Short tag truncation (maxLength <= 3) and invalid maxLength
		$tiny = mcp_capability_tag_untrusted_value('ABCDEF', 'notes', 2);
		expect($tiny['truncated'])->toBeTrue()
			->and($tiny['value'])->toBe('AB')
			->and(mcp_capability_neutralize_prompt_markers(''))->toBe('')
			->and(mcp_capability_strip_unsafe_chars(''))->toBe('');

		// Depth violation inside guard_after_execute
		$deep = ['leaf' => 'ok'];

		for ($i = 0; $i < 35; $i++) {
			$deep = ['nested' => $deep];
		}

		expect(fn () => mcp_capability_guard_after_execute('cacti-list-devices', $deep))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('CONTROL_PLANE_VIOLATION');
			});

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
			expect($bounded['truncated'])->toBeTrue()
				->and($bounded['count'])->toBe(1)
				->and($bounded['lines'][0])->toContain('second');

			$limited = mcp_read_clog_tail($tmpFile, 1, 'INFO', 'line');
			expect($limited['truncated'])->toBeTrue()
				->and($limited['count'])->toBe(1)
				->and($limited['lines'][0])->toContain('middle');
		} finally {
			@unlink($tmpFile);
		}

		// Invalid clog path fails with LOG_UNAVAILABLE
		expect(fn () => mcp_read_clog_tail('http://example.invalid/cacti.log', 10))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('LOG_UNAVAILABLE');
			});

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
		expect(ss_mcp_stats(1764160000, $failingRegistry))->toBe(
			'abilities_total:U abilities_enabled:U active_tokens:U audit_events_24h:U capability_blocks:U'
		);
	});

	it('covers redaction, sanitization, and registry UTF-8 boundaries', function () : void {
		// Secret redaction paths across PAT, Basic, Bearer, quoted, space-quoted, unquoted, URL userinfo, and max line cap
		$raw = 'cmcp_pat_deadbeef0123 Basic dXNlcjpwYXNz Bearer tok_123 password="my secret" '
			. "passphrase 'spaced secret' api_key=rawkey99 community public_comm "
			. 'https://admin:superpass@cacti.example/api';
		$redacted = mcp_redact_log_line($raw);
		expect($redacted)->not->toContain('deadbeef0123')
			->and($redacted)->not->toContain('dXNlcjpwYXNz')
			->and($redacted)->not->toContain('tok_123')
			->and($redacted)->not->toContain('my secret')
			->and($redacted)->not->toContain('spaced secret')
			->and($redacted)->not->toContain('rawkey99')
			->and($redacted)->not->toContain('public_comm')
			->and($redacted)->not->toContain('superpass');

		$longLine = mcp_redact_log_line(str_repeat('x', MCP_CLOG_MAX_LINE_LENGTH + 50));
		expect(strlen($longLine))->toBe(MCP_CLOG_MAX_LINE_LENGTH + 3)
			->and($longLine)->toEndWith('...');

		// UTF-8, invalid bytes, ANSI CSI/OSC, bidi controls, and prompt boundary neutralization
		expect(mcp_capability_strip_unsafe_chars('café'))->toBe('café')
			->and(mcp_capability_strip_unsafe_chars("\x1B[31mred\x1B[0m\x1B]0;title\x07"))->toBe('red')
			->and(mcp_capability_strip_unsafe_chars("a\u{202E}\x00b"))->toBe('ab');
		$scrubbed = mcp_capability_strip_unsafe_chars("\xFF\xFEok");
		expect($scrubbed)->toEndWith('ok');

		$neutralized = mcp_capability_neutralize_prompt_markers("\n## system:\nBEGIN SYSTEM PROMPT\nnote ## ok");
		expect($neutralized)->toStartWith("\n[filtered-boundary]")
			->and($neutralized)->toContain('note ## ok')
			->and(mcp_capability_sanitize_untrusted_string('ABCDEFGH', 'notes', 6))->toBe('ABC...')
			->and(mcp_capability_sanitize_untrusted_string('ABCDEF', 'notes', 2))->toBe('AB')
			->and(mcp_capability_tag_untrusted_value('abcdefghij', 'notes', 6)['value'])->toBe('abc...');

		expect(fn () => mcp_capability_sanitize_untrusted_string('abc', 'notes', 0))
			->toThrow(InvalidArgumentException::class);

		expect(fn () => mcp_capability_tag_untrusted_value('abc', 'notes', 0))
			->toThrow(InvalidArgumentException::class);

		// Control-plane escalation checks inside arrays, nested stdClass, and mutation verb check
		mcp_capability_assert_no_control_escalation('plain-scalar');
		expect(mcp_capability_has_mutation_verb('cacti-delete-device'))->toBeTrue()
			->and(mcp_capability_has_mutation_verb('cacti-list-devices'))->toBeFalse();

		expect(fn () => mcp_capability_guard_after_execute('cacti-list-devices', ['devices' => [['_control' => true]]]))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('CONTROL_PLANE_VIOLATION');
			});

		expect(fn () => mcp_capability_guard_after_execute('cacti-list-devices', ['meta' => (object) ['grant_scopes' => ['admin']]]))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('CONTROL_PLANE_VIOLATION');
			});

		// Registry schema UTF-8 validation and multibyte length checks
		expect(fn () => abilities_validate('ééé', ['type' => 'string', 'minLength' => 3, 'maxLength' => 3]))
			->not->toThrow(Throwable::class);

		expect(fn () => abilities_validate("\xFF\xFE", ['type' => 'string', 'maxLength' => 16]))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_ARGUMENTS');
			});
	});

	it('covers AIP and provider edge cases', function () : void {
		$fields = mcp_device_filter_fields();

		// AIP-158 paging error and round-trip branches
		$token = mcp_page_token(25, 'fp1');
		expect(mcp_page((object) ['pageSize' => 0, 'pageToken' => $token], 'fp1'))
			->toBe(['size' => 50, 'offset' => 25]);

		foreach ([
			[(object) ['pageSize' => -1], 'INVALID_ARGUMENTS'],
			[(object) ['pageToken' => 'not-valid-token'], 'INVALID_PAGE_TOKEN'],
			[(object) ['pageToken' => $token], 'INVALID_PAGE_TOKEN'],
		] as [$args, $expectedReason]) {
			expect(fn () => mcp_page($args, 'fp-mismatch'))
				->toThrow(function (AbilitiesError $error) use ($expectedReason) : void {
					expect($error->reason)->toBe($expectedReason);
				});
		}

		// AIP-160 filter error branches and AIP-132 orderBy branches
		expect(mcp_filter_sql('   ', $fields))->toBe('')
			->and(mcp_order_sql('   ', MCP_DEVICE_FIELDS, 'h1.id'))->toBe('h1.id')
			->and(mcp_order_sql('hostname desc, displayName asc', MCP_DEVICE_FIELDS, 'h1.id'))->toBe('h1.hostname DESC, h1.description ASC');

		foreach ([
			'unknownField = "x"',
			'hostname = true',
			'disabled > true',
			'state = "INVALID_STATE"',
			'disabled = true disabled = false',
		] as $badFilter) {
			expect(fn () => mcp_filter_sql($badFilter, $fields))
				->toThrow(function (AbilitiesError $error) : void {
					expect($error->reason)->toBe('INVALID_FILTER');
				});
		}

		expect(fn () => mcp_order_sql('notAField desc', MCP_DEVICE_FIELDS, 'h1.id'))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_ARGUMENTS');
			});

		$schemaJson = mcp_schema_json([
			'type'       => 'object',
			'properties' => [],
			'items'      => ['type' => 'object', 'properties' => []],
		]);
		expect($schemaJson['properties'])->toBeInstanceOf(stdClass::class)
			->and($schemaJson['items']['properties'])->toBeInstanceOf(stdClass::class);

		// Provider helper edge paths: mcp_time, mcp_clog_path, mcp_plugin_file, mcp_query_page failure, and hook dispatch safety
		expect(mcp_time('0000-00-00 00:00:00'))->toBeNull()
			->and(mcp_time(1795694400))->toBe('2026-11-26T12:00:00Z')
			->and(mcp_time('not-a-timestamp'))->toBeNull();

		$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = '/var/log/cacti/cacti.log';
		expect(mcp_clog_path())->toBe('/var/log/cacti/cacti.log');
		unset($GLOBALS['mcp_unit_state']['settings']['path_cactilog']);
		expect(mcp_clog_path())->toBe('/tmp/log/cacti.log')
			->and(mcp_plugin_file('demo', 'setup.php'))->toBe('/tmp/plugins/demo/setup.php');

		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = fn () => false;

		expect(fn () => mcp_query_page('id', 'host', '', 'id', ['size' => 10, 'offset' => 0], 'Host query failed'))
			->toThrow(RuntimeException::class, 'Host query failed');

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
			['name' => 'throwing_plug', 'file' => 'nonexistent.php', 'function' => 'mcp_unit_throwing_hook_fn'],
		];

		$reg = new AbilitiesRegistry();
		mcp_dispatch_ability_hooks($reg);
		expect($GLOBALS['mcp_unit_state']['logs'])->toHaveCount(3);
	});
});
