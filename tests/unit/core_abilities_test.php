<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

declare(strict_types=1);

namespace {
	require_once __DIR__ . '/../../lib/providers.php';

	$GLOBALS['mcp_unit_state'] = [
		'realms'          => [],
		'sites'           => [],
		'pollers'         => [],
		'trees'           => [],
		'allowed_trees'   => [],
		'graphs'          => [],
		'allowed_graphs'  => [],
		'devices'         => [],
		'allowed_devices' => [],
		'data_sources'    => [],
		'settings'        => [],
		'queries'         => [],
		'logs'            => [],
	];

	if (!function_exists('db_qstr')) {
		function db_qstr(string $value) : string {
			return "'" . addslashes($value) . "'";
		}
	}

	if (!function_exists('read_config_option')) {
		function read_config_option(string $name, bool $force = false) : mixed {
			return $GLOBALS['mcp_unit_state']['settings'][$name] ?? '';
		}
	}

	if (!function_exists('is_realm_allowed')) {
		function is_realm_allowed(int $realm, int|bool $check_user = false) : bool {
			$user = is_int($check_user) ? $check_user : 0;

			return in_array($realm, $GLOBALS['mcp_unit_state']['realms'][$user] ?? [], true);
		}
	}

	if (!function_exists('api_plugin_is_enabled')) {
		function api_plugin_is_enabled(string $plugin) : bool {
			return true;
		}
	}

	if (!function_exists('cacti_log')) {
		function cacti_log(string $message, bool $output = false, string $facility = '') : bool {
			$GLOBALS['mcp_unit_state']['logs'][] = [$message, $output, $facility];

			return true;
		}
	}

	if (!function_exists('get_allowed_devices')) {
		function get_allowed_devices(string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $device_id = 0) : array {
			$GLOBALS['mcp_unit_state']['queries'][] = ['fn' => 'get_allowed_devices', 'where' => $sql_where, 'order' => $sql_order, 'limit' => $sql_limit, 'user' => $user_id];
			$rows = $GLOBALS['mcp_unit_state']['devices'][$user_id] ?? [];
			$total_rows = count($rows);

			if ($device_id > 0) {
				return array_values(array_filter($rows, fn (array $r) => (int) $r['id'] === $device_id));
			}

			if ($sql_limit === '') {
				return $rows;
			}
			[$offset, $limit] = array_map('intval', explode(',', $sql_limit));

			return array_slice($rows, $offset, $limit);
		}
	}

	if (!function_exists('is_device_allowed')) {
		function is_device_allowed(int $device_id, int $user_id = 0) : bool {
			return in_array($device_id, $GLOBALS['mcp_unit_state']['allowed_devices'][$user_id] ?? [], true);
		}
	}

	if (!function_exists('get_allowed_trees')) {
		function get_allowed_trees(bool $edit = false, bool $return_sql = false, string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0) : array {
			$GLOBALS['mcp_unit_state']['queries'][] = ['fn' => 'get_allowed_trees', 'where' => $sql_where, 'order' => $sql_order, 'limit' => $sql_limit, 'user' => $user_id];
			$rows = $GLOBALS['mcp_unit_state']['trees'];
			$total_rows = count($rows);

			if ($sql_limit === '') {
				return $rows;
			}
			[$offset, $limit] = array_map('intval', explode(',', $sql_limit));

			return array_slice($rows, $offset, $limit);
		}
	}

	if (!function_exists('is_tree_allowed')) {
		function is_tree_allowed(int $tree_id, int $user_id = 0) : bool {
			return in_array($tree_id, $GLOBALS['mcp_unit_state']['allowed_trees'][$user_id] ?? [], true);
		}
	}

	if (!function_exists('get_allowed_graphs')) {
		function get_allowed_graphs(string $sql_where = '', string $sql_order = 'gtg.title_cache', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $graph_id = 0) : array {
			$GLOBALS['mcp_unit_state']['queries'][] = ['fn' => 'get_allowed_graphs', 'where' => $sql_where, 'order' => $sql_order, 'limit' => $sql_limit, 'user' => $user_id];
			$rows = $GLOBALS['mcp_unit_state']['graphs'];
			$total_rows = count($rows);

			if ($sql_limit === '') {
				return $rows;
			}
			[$offset, $limit] = array_map('intval', explode(',', $sql_limit));

			return array_slice($rows, $offset, $limit);
		}
	}

	if (!function_exists('is_graph_allowed')) {
		function is_graph_allowed(int $local_graph_id, int $user_id = 0) : bool {
			return in_array($local_graph_id, $GLOBALS['mcp_unit_state']['allowed_graphs'][$user_id] ?? [], true);
		}
	}

	if (!function_exists('db_fetch_assoc_prepared')) {
		function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : array|false {
			$GLOBALS['mcp_unit_state']['queries'][] = ['sql' => $sql, 'params' => $params];

			if ($sql === 'SELECT id, exposed FROM plugin_mcp_ability') {
				return [];
			}

			if (str_contains($sql, 'FROM plugin_hooks')) {
				return [];
			}

			$slice = function (array $rows, string $query) : array {
				if (preg_match('/LIMIT (\d+) OFFSET (\d+)/', $query, $m)) {
					return array_slice($rows, (int) $m[2], (int) $m[1]);
				}

				return $rows;
			};

			if (str_contains($sql, 'FROM sites AS s')) {
				return $slice($GLOBALS['mcp_unit_state']['sites'], $sql);
			}

			if (str_contains($sql, 'FROM poller AS p')) {
				return $slice($GLOBALS['mcp_unit_state']['pollers'], $sql);
			}

			if (str_contains($sql, 'FROM data_local AS dl')) {
				$filtered = array_values(array_filter(
					$GLOBALS['mcp_unit_state']['data_sources'],
					fn (array $row) => in_array((int) $row['host_id'], $params, true)
				));

				return $slice($filtered, $sql);
			}

			return [];
		}
	}
}

namespace Tests\Unit {
	use AbilitiesError;
	use AbilitiesRegistry;
	use PHPUnit\Framework\TestCase;
	use stdClass;

function wm_test_core_abilities_test_principal(int $userId) {
			return ['token_id' => 1, 'token_kind' => 'pat', 'user_id' => $userId, 'scopes' => ['abilities:read']];
		}

beforeEach(function () {
			date_default_timezone_set('UTC');
			$GLOBALS['config']         = ['cacti_version' => '1.2.31', 'base_path' => '/tmp'];
			$GLOBALS['mcp_unit_state'] = [
				'realms' => [
					7  => [3, 7, 15, 19],
					8  => [],
					9  => [18],
					10 => [4, 5],
				],
				'sites' => [
					[
						'id' => '1', 'name' => 'US West', 'address1' => '100 Main St', 'address2' => '',
						'city' => 'Seattle', 'state' => 'WA', 'postal_code' => '98101', 'country' => 'US',
						'timezone' => 'America/Los_Angeles', 'latitude' => '47.6062', 'longitude' => '-122.3321',
						'zoom' => '10', 'alternate_id' => 'sea-1', 'notes' => 'Primary DC',
					],
					[
						'id' => '2', 'name' => 'EU Central', 'address1' => '200 Ring', 'address2' => '',
						'city' => 'Frankfurt', 'state' => 'HE', 'postal_code' => '60311', 'country' => 'DE',
						'timezone' => 'Europe/Berlin', 'latitude' => '50.1109', 'longitude' => '8.6821',
						'zoom' => '10', 'alternate_id' => 'fra-1', 'notes' => 'Secondary DC',
					],
				],
				'pollers' => [
					[
						'id' => '1', 'disabled' => '', 'name' => 'Main Poller', 'notes' => 'Primary',
						'status' => '2', 'timezone' => 'UTC', 'hostname' => 'cacti-main.example',
						'total_time' => '12.5', 'max_time' => '25.0', 'min_time' => '5.0', 'avg_time' => '10.0',
						'total_polls' => '1000', 'processes' => '4', 'threads' => '8', 'sync_interval' => '7200',
						'snmp' => '450', 'script' => '12', 'server' => '5',
						'last_update' => '2026-11-26 00:00:00', 'last_status' => '2026-11-26 00:00:00',
						'last_sync' => '0000-00-00 00:00:00', 'requires_sync' => '',
						// Secret columns injected in fixture to verify they are never projected.
						'dbpass' => 'super-secret-db-pass', 'dbsslkey' => '/etc/ssl/private/poller-key.pem',
						'dbuser' => 'cacti_secret_user', 'dbsslcert' => '/etc/ssl/cert.pem', 'dbsslca' => '/etc/ssl/ca.pem',
					],
					[
						'id' => '2', 'disabled' => 'on', 'name' => 'Remote Edge', 'notes' => '',
						'status' => '3', 'timezone' => 'UTC', 'hostname' => 'poller2.example',
						'total_time' => '4.2', 'max_time' => '8.0', 'min_time' => '2.0', 'avg_time' => '4.0',
						'total_polls' => '50', 'processes' => '2', 'threads' => '4', 'sync_interval' => '7200',
						'snmp' => '80', 'script' => '1', 'server' => '0',
						'last_update' => '2026-11-25 12:00:00', 'last_status' => '2026-11-25 12:00:00',
						'last_sync' => '2026-11-25 11:00:00', 'requires_sync' => 'on',
						'dbpass' => 'remote-secret-pass', 'dbsslkey' => '/etc/ssl/private/remote.key',
					],
					[
						'id' => '3', 'disabled' => '', 'name' => 'Heartbeat Poller', 'notes' => '',
						'status' => '6', 'timezone' => 'UTC', 'hostname' => 'poller3.example',
						'total_time' => '1.1', 'max_time' => '2.0', 'min_time' => '0.5', 'avg_time' => '1.0',
						'total_polls' => '10', 'processes' => '1', 'threads' => '1', 'sync_interval' => '7200',
						'snmp' => '10', 'script' => '0', 'server' => '0',
						'last_update' => '2026-11-25 12:00:00', 'last_status' => '2026-11-25 12:00:00',
						'last_sync' => '2026-11-25 11:00:00', 'requires_sync' => '',
					],
				],
				// Cacti 1.2.31 get_allowed_trees() selects only id and name; metadata comes from graph_tree.
				'trees' => [
					['id' => '10', 'name' => 'Core Network'],
					['id' => '20', 'name' => 'Restricted Tree'],
				],
				'tree_meta' => [
					['id' => '10', 'enabled' => 'on', 'locked' => '0', 'sort_type' => '1', 'sequence' => '1', 'last_modified' => '2026-11-26 01:00:00'],
					['id' => '20', 'enabled' => '', 'locked' => '1', 'sort_type' => '2', 'sequence' => '2', 'last_modified' => '2026-11-26 02:00:00'],
				],
				'allowed_trees' => [
					7  => [10],
					10 => [10, 20],
				],
				// Cacti 1.2.31 get_allowed_graphs() omits graph_template_id; enrichment fetches it from graph_local.
				'graphs' => [
					['local_graph_id' => '101', 'title_cache' => 'Router1 - Traffic', 'host_id' => '1', 'description' => 'Router1', 'template_name' => 'Interface - Traffic', 'width' => '600', 'height' => '200', 'snmp_query_id' => '1', 'snmp_index' => '10'],
					['local_graph_id' => '102', 'title_cache' => 'Secret Host - CPU', 'host_id' => '99', 'description' => 'Secret Host', 'template_name' => 'CPU Usage', 'width' => '600', 'height' => '200', 'snmp_query_id' => '0', 'snmp_index' => ''],
				],
				'graph_meta' => [
					['local_graph_id' => '101', 'graph_template_id' => '5'],
					['local_graph_id' => '102', 'graph_template_id' => '6'],
				],
				'allowed_graphs' => [
					7  => [101],
					10 => [101, 102],
				],
				'devices' => [
					7 => [['id' => '1', 'description' => 'Router1', 'hostname' => 'r1.example']],
				],
				'allowed_devices' => [
					7 => [1],
				],
				'data_sources' => [
					[
						'id' => '501', 'host_id' => '1', 'data_template_id' => '41', 'snmp_query_id' => '1',
						'snmp_index' => '10', 'orphan' => '0', 'name_cache' => 'Router1 - Traffic - Gi0/1',
						'active' => 'on', 'rrd_step' => '300', 'data_source_profile_id' => '1',
						'template_name' => 'Interface - Traffic', 'host_description' => 'Router1',
						// Secret input field value injected in fixture to prove it never reaches output.
						'input_value' => 'secret-snmp-community-value',
					],
					[
						'id' => '502', 'host_id' => '99', 'data_template_id' => '42', 'snmp_query_id' => '0',
						'snmp_index' => '', 'orphan' => '0', 'name_cache' => 'Unauthorized Host - Load',
						'active' => 'on', 'rrd_step' => '300', 'data_source_profile_id' => '1',
						'template_name' => 'Load Average', 'host_description' => 'Unauthorized Host',
					],
				],
				'settings'        => [],
				'queries'         => [],
				'logs'            => [],
				'tables'          => [],
				'columns'         => [],
				'hooks'           => [],
				'hooks_enabled'   => [],
				'realms_written'  => [],
				'enabled_plugins' => ['mcp' => true],
				'affected_rows'   => 0,
				'callbacks'       => [],
			];
			mcp_exposure_map(true);
			$this->registry = mcp_registry();
			$this->audit    = function (string $id, string $name, string $outcome) : void {};
			$this->tempDir  = sys_get_temp_dir() . '/mcp-unit-' . bin2hex(random_bytes(6));
			mkdir($this->tempDir, 0700, true);
		});

afterEach(function () {
			if (is_dir($this->tempDir)) {
				foreach (glob($this->tempDir . '/*') ?: [] as $file) {
					@unlink($file);
				}
				@rmdir($this->tempDir);
			}
		});

it('all nine builtins are read only non destructive and idempotent', function () {
			$all = $this->registry->all();
			$ids = array_column($all, 'id');

			expect($all)->toHaveCount(9);
			foreach ([
				'cacti-get-system-info',
				'cacti-list-devices',
				'cacti-get-device',
				'cacti-list-sites',
				'cacti-list-pollers',
				'cacti-list-trees',
				'cacti-list-graphs',
				'cacti-list-data-sources',
				'cacti-get-clog',
			] as $expected) {
				expect($ids)->toContain($expected);
			}

			foreach ($all as $ability) {
				expect($ability['annotations'])->toBe(['readOnly' => true, 'destructive' => false, 'idempotent' => true]);
			}
		});

it('list sites supports pagination filtering and realm enforcement', function () {
			$first = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1, 'orderBy' => 'displayName desc'], $this->audit)['result'];
			expect($first['sites'])->toHaveCount(1);
			expect($first['sites'][0]['name'])->toBe('sites/1');
			expect($first['sites'][0]['displayName'])->toBe('US West');
			expect($first['nextPageToken'])->toBeString();

			$second = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1, 'pageToken' => $first['nextPageToken'], 'orderBy' => 'displayName desc'], $this->audit)['result'];
			expect($second['sites'])->toHaveCount(1);
			expect($second['sites'][0]['name'])->toBe('sites/2');
			expect($second['nextPageToken'])->toBeNull();

			$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-sites', (object) ['filter' => 'country = "US" AND city = "Seattle"'], $this->audit);
			$lastQuery = end($GLOBALS['mcp_unit_state']['queries']);
			expect($lastQuery['sql'])->toContain("s.country = 'US' AND s.city = 'Seattle'");

			// Invalid filter field rejected
			expect(static function (): void {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-sites', (object) ['filter' => 'secret = "x"'], $this->audit);
			})->toThrow(AbilitiesError::class);
		});

it('list sites denied without realm', function () {
			expect(static function (): void {
				$this->registry->execute(wm_test_core_abilities_test_principal(8), 'cacti-list-sites', new stdClass(), $this->audit);
			})->toThrow(AbilitiesError::class);
		});

it('list pollers strictly excludes database and tls secrets', function () {
			$result = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-pollers', (object) ['filter' => 'state = "IDLE" AND disabled = false'], $this->audit)['result'];
			$json   = (string) json_encode($result);

			expect($result['pollers'])->toHaveCount(3);
			expect($result['pollers'][0]['name'])->toBe('pollers/1');
			expect($result['pollers'][0]['state'])->toBe('IDLE');
			expect($result['pollers'][0]['disabled'])->toBe(false);
			expect($result['pollers'][1]['state'])->toBe('DOWN');
			expect($result['pollers'][1]['disabled'])->toBe(true);
			expect($result['pollers'][1]['requiresSync'])->toBe(true);
			expect($result['pollers'][2]['state'])->toBe('HEARTBEAT');

			expect($json)->not->toContain('super-secret-db-pass');
			expect($json)->not->toContain('remote-secret-pass');
			expect($json)->not->toContain('poller-key.pem');
			expect($json)->not->toContain('cacti_secret_user');
			expect($json)->not->toContain('dbpass');
			expect($json)->not->toContain('dbsslkey');

			$lastQuery = end($GLOBALS['mcp_unit_state']['queries']);
			expect($lastQuery['sql'])->not->toContain('dbpass');
			expect($lastQuery['sql'])->not->toContain('dbsslkey');
			expect($lastQuery['sql'])->toContain("p.status = 2 AND p.disabled = ''");

			// Cacti POLLER_STATUS_DOWN (3) and POLLER_STATUS_HEARTBEAT (6) filter mapping.
			$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-pollers', (object) ['filter' => 'state = "DOWN"'], $this->audit);
			expect(end($GLOBALS['mcp_unit_state']['queries'])['sql'])->toContain('p.status = 3');
			$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-pollers', (object) ['filter' => 'state = "HEARTBEAT"'], $this->audit);
			expect(end($GLOBALS['mcp_unit_state']['queries'])['sql'])->toContain('p.status = 6');

			// Filtering by credential column must be rejected
			expect(static function (): void {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-pollers', (object) ['filter' => 'dbpass = "x"'], $this->audit);
			})->toThrow(AbilitiesError::class);
		});

it('list trees enforces realm and is tree allowed', function () {
			$result = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-trees', new stdClass(), $this->audit)['result'];
			expect($result['trees'])->toHaveCount(1);
			expect($result['trees'][0]['name'])->toBe('trees/10');
			expect($result['trees'][0]['displayName'])->toBe('Core Network');
			expect($result['trees'][0]['enabled'])->toBeTrue();
			expect($result['trees'][0]['locked'])->toBeFalse();
			expect($result['trees'][0]['sortType'])->toBe(1);
			expect($result['trees'][0]['sequence'])->toBe(1);
			expect($result['trees'][0]['lastModifiedTime'])->toBe('2026-11-26T01:00:00Z');

			// Metadata lookup only requested the authorized tree ID.
			$metaQuery = end($GLOBALS['mcp_unit_state']['queries']);
			expect($metaQuery['sql'])->toContain('FROM graph_tree');
			expect($metaQuery['params'])->toBe([10]);

			// User 10 with realm 4 (Trees admin) and both trees allowed sees both with enriched metadata.
			$adminResult = $this->registry->execute(wm_test_core_abilities_test_principal(10), 'cacti-list-trees', new stdClass(), $this->audit)['result'];
			expect($adminResult['trees'])->toHaveCount(2);
			expect($adminResult['trees'][1]['enabled'])->toBeFalse();
			expect($adminResult['trees'][1]['locked'])->toBeTrue();
			expect($adminResult['trees'][1]['sortType'])->toBe(2);

			// User 8 without realm 7 or 4 is denied.
			expect(static function (): void {
				$this->registry->execute(wm_test_core_abilities_test_principal(8), 'cacti-list-trees', new stdClass(), $this->audit);
			})->toThrow(AbilitiesError::class);
		});

it('list graphs enforces realm and is graph allowed', function () {
			$result = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-graphs', (object) ['filter' => 'device = "devices/1"'], $this->audit)['result'];
			expect($result['graphs'])->toHaveCount(1);
			expect($result['graphs'][0]['name'])->toBe('graphs/101');
			expect($result['graphs'][0]['device'])->toBe('devices/1');
			expect($result['graphs'][0]['graphTemplate'])->toBe('graphTemplates/5');
			expect((string) json_encode($result))->not->toContain('Secret Host');

			$graphQueries = array_values(array_filter(
				$GLOBALS['mcp_unit_state']['queries'],
				fn (array $q) => ($q['fn'] ?? '') === 'get_allowed_graphs'
			));
			expect(end($graphQueries)['where'])->toBe('gl.host_id = 1');

			$metaQuery = end($GLOBALS['mcp_unit_state']['queries']);
			expect($metaQuery['sql'])->toContain('FROM graph_local AS gl');
			expect($metaQuery['params'])->toBe([101]);

			expect(static function (): void {
				$this->registry->execute(wm_test_core_abilities_test_principal(8), 'cacti-list-graphs', new stdClass(), $this->audit);
			})->toThrow(AbilitiesError::class);
		});

it('list data sources scopes to allowed devices and excludes secrets', function () {
			$result = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-data-sources', (object) ['filter' => 'active = true'], $this->audit)['result'];
			$json   = (string) json_encode($result);

			expect($result['dataSources'])->toHaveCount(1);
			expect($result['dataSources'][0]['name'])->toBe('dataSources/501');
			expect($result['dataSources'][0]['device'])->toBe('devices/1');
			expect($result['dataSources'][0]['active'])->toBeTrue();
			expect($json)->not->toContain('Unauthorized Host');
			expect($json)->not->toContain('secret-snmp-community-value');

			$lastQuery = end($GLOBALS['mcp_unit_state']['queries']);
			expect($lastQuery['sql'])->not->toContain('data_input_data');
			expect($lastQuery['params'])->toBe([1]);

			// A user with realm 3 but zero permitted devices gets an empty page without querying data_local.
			$GLOBALS['mcp_unit_state']['devices'][7] = [];
			$GLOBALS['mcp_unit_state']['queries']    = [];
			$empty = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-data-sources', new stdClass(), $this->audit)['result'];
			expect($empty)->toBe(['dataSources' => [], 'nextPageToken' => null]);
			$sqlQueries = array_filter($GLOBALS['mcp_unit_state']['queries'], fn (array $q) => isset($q['sql']) && str_contains($q['sql'], 'data_local'));
			expect($sqlQueries)->toBe([]);
		});

it('get clog filters redacts secrets and enforces view logs realm', function () {
			$logFile = $this->tempDir . '/cacti.log';
			file_put_contents($logFile, implode("\n", [
				'2026-11-26 10:00:00 - SYSTEM STATS: Time:1.2',
				'2026-11-26 10:01:00 - CMDPHP ERROR: Auth failed password="my-db-password" token=cmcp_pat_' . str_repeat('a', 64),
				'2026-11-26 10:02:00 - CMDPHP ERROR: Header Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.secret',
				'2026-11-26 10:03:00 - CMDPHP WARNING: Connecting mysql://cacti:urlsecret@db.internal/cacti community=public123',
				'2026-11-26 10:04:00 - CMDPHP ERROR: SNMP timeout on host 10.0.0.5',
			]) . "\n");
			$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = $logFile;

			// Severity + limit filtering + redaction
			$errors = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-clog', (object) ['severity' => 'ERROR', 'lines' => 2], $this->audit)['result'];
			$json   = (string) json_encode($errors);

			expect($errors['count'])->toBe(2);
			expect($errors['truncated'])->toBeTrue();
			expect($errors['lines'][1])->toContain('SNMP timeout');
			expect($json)->not->toContain('eyJhbGciOiJIUzI1NiJ9');
			expect($json)->not->toContain($logFile);

			// Full tail redaction check across all secret patterns
			$all     = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-clog', (object) ['lines' => 10], $this->audit)['result'];
			$allText = implode("\n", $all['lines']);
			expect($all['count'])->toBe(5);
			expect($all['truncated'])->toBeFalse();
			expect($allText)->not->toContain('my-db-password');
			expect($allText)->not->toContain('cmcp_pat_');
			expect($allText)->not->toContain('eyJhbGciOiJIUzI1NiJ9');
			expect($allText)->not->toContain('urlsecret');
			expect($allText)->not->toContain('public123');
			expect($allText)->toContain('[redacted]');

			// Search filter is case-insensitive plain substring and runs after redaction (no secret oracle)
			$searched = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-clog', (object) ['search' => 'snmp timeout'], $this->audit)['result'];
			expect($searched['count'])->toBe(1);
			$secretOracle = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-clog', (object) ['search' => 'my-db-password'], $this->audit)['result'];
			expect($secretOracle['count'])->toBe(0);

			// Whitespace-separated quoted secrets are redacted
			expect(mcp_redact_log_line('DB_Pass "space secret" host=db'))->not->toContain('space secret');

			// Whitespace-only orderBy falls back cleanly to default ordering
			$wsOrder = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-sites', (object) ['orderBy' => '   '], $this->audit)['result'];
			expect($wsOrder['sites'])->toHaveCount(2);

			// Realm 18 (Log Administration) also permitted
			$adminLog = $this->registry->execute(wm_test_core_abilities_test_principal(9), 'cacti-get-clog', (object) ['lines' => 1], $this->audit)['result'];
			expect($adminLog['count'])->toBe(1);

			// User without realm 18 or 19 is denied
			expect(static function (): void {
				$this->registry->execute(wm_test_core_abilities_test_principal(8), 'cacti-get-clog', new stdClass(), $this->audit);
			})->toThrow(AbilitiesError::class);
		});

it('get clog returns log unavailable for missing log file', function () {
			$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = $this->tempDir . '/does-not-exist.log';

			try {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-clog', new stdClass(), $this->audit);
				$this->fail('Expected AbilitiesError for missing log file');
			} catch (AbilitiesError $error) {
				expect($error->status)->toBe('FAILED_PRECONDITION');
				expect($error->reason)->toBe('LOG_UNAVAILABLE');
			}
		});

it('page token rejects mismatched filter across new list abilities', function () {
			$first = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1], $this->audit)['result'];
			expect($first['nextPageToken'])->toBeString();

			try {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1, 'pageToken' => $first['nextPageToken'], 'filter' => 'country = "US"'], $this->audit);
				$this->fail('Expected INVALID_PAGE_TOKEN');
			} catch (AbilitiesError $error) {
				expect($error->reason)->toBe('INVALID_PAGE_TOKEN');
			}
		});

it('enumeration and enrichment failures propagate instead of empty pages', function () {
			// Device list and single-device lookup throw RuntimeException when get_allowed_devices() returns false.
			$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_devices'] = fn () => false;

			foreach (['cacti-list-devices', 'cacti-list-data-sources'] as $ability) {
				try {
					$this->registry->execute(wm_test_core_abilities_test_principal(7), $ability, new stdClass(), $this->audit);
					$this->fail('Expected RuntimeException for ' . $ability);
				} catch (\RuntimeException $error) {
					expect($error->getMessage())->toBe('Device query failed');
				}
			}

			try {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-device', (object) ['name' => 'devices/1'], $this->audit);
				$this->fail('Expected RuntimeException for cacti-get-device');
			} catch (\RuntimeException $error) {
				expect($error->getMessage())->toBe('Device query failed');
			}

			// Multi-batch mcp_allowed_device_ids() throws when a later batch fails instead of returning partial IDs.
			$batchCalls = 0;
			$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_devices'] = function () use (&$batchCalls) : array|false {
				$batchCalls++;

				if ($batchCalls === 1) {
					return array_map(fn (int $i) => ['id' => (string) $i], range(1, 1000));
				}

				return false;
			};

			try {
				mcp_allowed_device_ids(7);
				$this->fail('Expected RuntimeException on second-batch failure');
			} catch (\RuntimeException $error) {
				expect($error->getMessage())->toBe('Device query failed');
			}
			unset($GLOBALS['mcp_unit_state']['callbacks']['get_allowed_devices']);

			// Tree and graph enumeration failures propagate.
			$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_trees'] = fn () => false;

			try {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-trees', new stdClass(), $this->audit);
				$this->fail('Expected RuntimeException for cacti-list-trees');
			} catch (\RuntimeException $error) {
				expect($error->getMessage())->toBe('Tree query failed');
			}
			unset($GLOBALS['mcp_unit_state']['callbacks']['get_allowed_trees']);

			$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_graphs'] = fn () => false;

			try {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-graphs', new stdClass(), $this->audit);
				$this->fail('Expected RuntimeException for cacti-list-graphs');
			} catch (\RuntimeException $error) {
				expect($error->getMessage())->toBe('Graph query failed');
			}
			unset($GLOBALS['mcp_unit_state']['callbacks']['get_allowed_graphs']);

			// Tree and graph metadata enrichment failures propagate.
			$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = fn (string $sql) => str_contains($sql, 'FROM graph_tree') ? false : [];

			try {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-trees', new stdClass(), $this->audit);
				$this->fail('Expected RuntimeException for tree metadata query failure');
			} catch (\RuntimeException $error) {
				expect($error->getMessage())->toBe('Tree metadata query failed');
			}

			$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = fn (string $sql) => str_contains($sql, 'FROM graph_local') ? false : [];

			try {
				$this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-list-graphs', new stdClass(), $this->audit);
				$this->fail('Expected RuntimeException for graph metadata query failure');
			} catch (\RuntimeException $error) {
				expect($error->getMessage())->toBe('Graph metadata query failed');
			}
			unset($GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared']);

			// Empty enrichment lists return empty without querying.
			expect(mcp_enrich_tree_rows([]))->toBe([]);
			expect(mcp_enrich_graph_rows([]))->toBe([]);
		});

it('clog redacts pem private key blocks mixed quotes and truncates utf8 cleanly', function () {
			// Mixed-quoted assignment and whitespace-separated credential values are fully redacted.
			expect(mcp_redact_log_line('DB_PASS=alpha"bravo charlie"'))->toBe('DB_PASS=[redacted]');
			expect(mcp_redact_log_line('DB_PASS=alpha"bravo charlie"delta host=db'))->toBe('DB_PASS=[redacted] host=db');
			expect(mcp_redact_log_line("DB_PASS=alpha'bravo \"charlie\"'delta; host=db"))->toBe('DB_PASS=[redacted]; host=db');
			expect(mcp_redact_log_line('DB_PASS=alpha"unclosed secret tail'))->toBe('DB_PASS=[redacted]');
			expect(mcp_redact_log_line('password alpha"bravo charlie" host=db'))->toBe('password [redacted] host=db');
			expect(mcp_redact_log_line("password alpha'unclosed secret tail"))->toBe('password [redacted]');

			// Wholly-quoted and plain unquoted cases remain unchanged.
			expect(mcp_redact_log_line('DB_PASS="alpha bravo"'))->toBe('DB_PASS="[redacted]"');
			expect(mcp_redact_log_line('DB_PASS=alpha'))->toBe('DB_PASS=[redacted]');

			// Inline complete, unclosed, and trailing PEM private key markers are redacted.
			expect(mcp_redact_log_line('key=-----BEGIN PRIVATE KEY-----MIIEvQIBADAN-----END PRIVATE KEY-----'))->toBe('key=[redacted]');
			expect(mcp_redact_log_line('2026-11-26 10:00:00 - ERROR -----BEGIN RSA PRIVATE KEY-----'))->toBe('2026-11-26 10:00:00 - ERROR [redacted]');
			expect(mcp_redact_log_line('trailingBase64==-----END EC PRIVATE KEY-----'))->toBe('[redacted]');

			// Multi-line PEM private key block inside window is redacted completely including body lines.
			$logFile = $this->tempDir . '/pem.log';
			file_put_contents($logFile, implode("\n", [
				'2026-11-26 10:00:00 - INFO before key',
				'-----BEGIN PRIVATE KEY-----',
				'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQCsecretBodyOne',
				'QWERTYUIOPASDFGHJKLZXCVBNM1234567890secretBodyTwo==',
				'-----END PRIVATE KEY-----',
				'2026-11-26 10:00:01 - INFO after key',
			]) . "\n");
			$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = $logFile;

			$full     = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-clog', (object) ['lines' => 20], $this->audit)['result'];
			$fullText = implode("\n", $full['lines']);
			expect($fullText)->toContain('before key');
			expect($fullText)->toContain('after key');
			expect($fullText)->not->toContain('BEGIN PRIVATE KEY');
			expect($fullText)->not->toContain('END PRIVATE KEY');
			expect($fullText)->not->toContain('secretBodyOne');
			expect($fullText)->not->toContain('secretBodyTwo');

			// Search cannot act as an oracle against PEM body lines.
			$oracle = $this->registry->execute(wm_test_core_abilities_test_principal(7), 'cacti-get-clog', (object) ['search' => 'secretBodyOne'], $this->audit)['result'];
			expect($oracle['count'])->toBe(0);

			// Block whose BEGIN header precedes the maxBytes tail window is still redacted in full.
			$windowTail = mcp_read_clog_tail($logFile, 20, 'ALL', '', 130);
			$windowText = implode("\n", $windowTail['lines']);
			expect($windowTail['truncated'])->toBeTrue();
			expect($windowText)->toContain('after key');
			expect($windowText)->not->toContain('secretBodyOne');
			expect($windowText)->not->toContain('secretBodyTwo');
			expect($windowText)->not->toContain('END PRIVATE KEY');

			// Unclosed PEM block (missing END footer) fails closed through EOF, and single-line PEM in file does not leak into following lines.
			$unclosedLog = $this->tempDir . '/pem_unclosed.log';
			file_put_contents($unclosedLog, implode("\n", [
				'2026-11-26 10:00:00 - INFO inline -----BEGIN PRIVATE KEY-----abc-----END PRIVATE KEY-----',
				'2026-11-26 10:00:01 - INFO ok',
				"-----BEGIN PRI\u{200B}VATE KEY-----",
				'unclosedSecretBodyLine999',
			]) . "\n");
			$unclosedRes  = mcp_read_clog_tail($unclosedLog, 10);
			$unclosedText = implode("\n", $unclosedRes['lines']);
			expect($unclosedText)->toContain('INFO inline [redacted]');
			expect($unclosedText)->toContain('INFO ok');
			expect($unclosedText)->not->toContain('unclosedSecretBodyLine999');

			// UTF-8 byte truncation never splits 2-, 3-, or 4-byte characters and encodes cleanly to JSON.
			$cases = [
				str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 1) . 'é',
				str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 2) . '€',
				str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 3) . '😀',
				str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 2) . 'é' . 'x',
			];

			foreach ($cases as $utf8Line) {
				$redacted = mcp_redact_log_line($utf8Line);
				expect(mb_check_encoding($redacted, 'UTF-8'))->toBeTrue();
				expect(json_encode($redacted, JSON_THROW_ON_ERROR))->toBeString();
				expect($redacted)->toEndWith('...');
				expect(strlen($redacted))->toBeLessThanOrEqual(MCP_CLOG_MAX_LINE_LENGTH + 3);
			}

			expect(mcp_utf8_byte_truncate('abc', 0))->toBe('');
			expect(mcp_utf8_byte_truncate('abc', 10))->toBe('abc');
			expect(mcp_utf8_byte_truncate("\x80\x80\x80", 2))->toBe('');
		});

}
