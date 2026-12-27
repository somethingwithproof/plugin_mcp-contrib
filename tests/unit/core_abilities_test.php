<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

declare(strict_types=1);

describe('Core Abilities', function () {
	$registry = null;
	$audit    = null;
	$tempDir  = '';

	beforeEach(function () use (&$registry, &$audit, &$tempDir) : void {
		date_default_timezone_set('UTC');
		mcp_unit_reset_state();
		$GLOBALS['config'] = ['cacti_version' => '1.2.31', 'base_path' => '/tmp'];
		$GLOBALS['mcp_unit_state']['realms'] = [
			7  => [3, 7, 15, 19],
			8  => [],
			9  => [18],
			10 => [4, 5],
		];
		$GLOBALS['mcp_unit_state']['sites'] = [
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
		];
		$GLOBALS['mcp_unit_state']['pollers'] = [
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
		];
		// Cacti 1.2.31 get_allowed_trees() selects only id and name; metadata comes from graph_tree.
		$GLOBALS['mcp_unit_state']['trees'] = [
			['id' => '10', 'name' => 'Core Network'],
			['id' => '20', 'name' => 'Restricted Tree'],
		];
		$GLOBALS['mcp_unit_state']['tree_meta'] = [
			['id' => '10', 'enabled' => 'on', 'locked' => '0', 'sort_type' => '1', 'sequence' => '1', 'last_modified' => '2026-11-26 01:00:00'],
			['id' => '20', 'enabled' => '', 'locked' => '1', 'sort_type' => '2', 'sequence' => '2', 'last_modified' => '2026-11-26 02:00:00'],
		];
		$GLOBALS['mcp_unit_state']['allowed_trees'] = [
			7  => [10],
			10 => [10, 20],
		];
		// Cacti 1.2.31 get_allowed_graphs() omits graph_template_id; enrichment fetches it from graph_local.
		$GLOBALS['mcp_unit_state']['graphs'] = [
			['local_graph_id' => '101', 'title_cache' => 'Router1 - Traffic', 'host_id' => '1', 'description' => 'Router1', 'template_name' => 'Interface - Traffic', 'width' => '600', 'height' => '200', 'snmp_query_id' => '1', 'snmp_index' => '10'],
			['local_graph_id' => '102', 'title_cache' => 'Secret Host - CPU', 'host_id' => '99', 'description' => 'Secret Host', 'template_name' => 'CPU Usage', 'width' => '600', 'height' => '200', 'snmp_query_id' => '0', 'snmp_index' => ''],
		];
		$GLOBALS['mcp_unit_state']['graph_meta'] = [
			['local_graph_id' => '101', 'graph_template_id' => '5'],
			['local_graph_id' => '102', 'graph_template_id' => '6'],
		];
		$GLOBALS['mcp_unit_state']['allowed_graphs'] = [
			7  => [101],
			10 => [101, 102],
		];
		$GLOBALS['mcp_unit_state']['devices'] = [
			7 => [['id' => '1', 'description' => 'Router1', 'hostname' => 'r1.example']],
		];
		$GLOBALS['mcp_unit_state']['allowed_devices'] = [
			7 => [1],
		];
		$GLOBALS['mcp_unit_state']['data_sources'] = [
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
		];

		mcp_exposure_map(true);
		$registry = mcp_registry();
		$audit    = static function (string $id, string $name, string $outcome) : void {};
		$tempDir  = sys_get_temp_dir() . '/mcp-unit-' . bin2hex(random_bytes(6));
		mkdir($tempDir, 0700, true);
	});

	afterEach(function () use (&$tempDir) : void {
		if ($tempDir !== '' && is_dir($tempDir)) {
			foreach (glob($tempDir . '/*') ?: [] as $file) {
				@unlink($file);
			}
			@rmdir($tempDir);
		}
	});

	it('marks all twenty-one built-in abilities as read-only, non-destructive, and idempotent', function () use (&$registry) : void {
		$all = $registry->all();
		$ids = array_column($all, 'id');

		expect($all)->toHaveCount(21);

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
			'cacti-get-graph-data',
			'cacti-get-problems',
			'cacti-get-timeline',
			'cacti-diagnose-device',
			'cacti-get-poller-health',
			'cacti-compare-graph-data',
			'cacti-forecast-capacity',
			'cacti-get-changes',
			'cacti-list-maintenance',
			'cacti-get-top-interfaces',
			'cacti-find-monitoring-gaps',
			'cacti-get-topology',
		] as $expected) {
			expect($ids)->toContain($expected);
		}

		foreach ($all as $ability) {
			expect($ability['annotations'])->toBe(['readOnly' => true, 'destructive' => false, 'idempotent' => true]);
		}
	});

	it('supports pagination, filtering, and realm enforcement in list-sites', function () use (&$registry, &$audit) : void {
		$first = $registry->execute(mcp_unit_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1, 'orderBy' => 'displayName desc'], $audit)['result'];
		expect($first['sites'])->toHaveCount(1)
			->and($first['sites'][0]['name'])->toBe('sites/1')
			->and($first['sites'][0]['displayName'])->toBe('US West')
			->and($first['nextPageToken'])->toBeString();

		$second = $registry->execute(mcp_unit_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1, 'pageToken' => $first['nextPageToken'], 'orderBy' => 'displayName desc'], $audit)['result'];
		expect($second['sites'])->toHaveCount(1)
			->and($second['sites'][0]['name'])->toBe('sites/2')
			->and($second['nextPageToken'])->toBeNull();

		$registry->execute(mcp_unit_principal(7), 'cacti-list-sites', (object) ['filter' => 'country = "US" AND city = "Seattle"'], $audit);
		$lastQuery = end($GLOBALS['mcp_unit_state']['queries']);
		expect($lastQuery['sql'])->toContain("s.country = 'US' AND s.city = 'Seattle'");

		// Invalid filter field rejected
		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-list-sites', (object) ['filter' => 'secret = "x"'], $audit))
			->toThrow(AbilitiesError::class);
	});

	it('denies list-sites without realm', function () use (&$registry, &$audit) : void {
		expect(fn () => $registry->execute(mcp_unit_principal(8), 'cacti-list-sites', new stdClass(), $audit))
			->toThrow(AbilitiesError::class);
	});

	it('strictly excludes database and TLS secrets in list-pollers', function () use (&$registry, &$audit) : void {
		$result = $registry->execute(mcp_unit_principal(7), 'cacti-list-pollers', (object) ['filter' => 'state = "IDLE" AND disabled = false'], $audit)['result'];
		$json   = (string) json_encode($result);

		expect($result['pollers'])->toHaveCount(3)
			->and($result['pollers'][0]['name'])->toBe('pollers/1')
			->and($result['pollers'][0]['state'])->toBe('IDLE')
			->and($result['pollers'][0]['disabled'])->toBeFalse()
			->and($result['pollers'][1]['state'])->toBe('DOWN')
			->and($result['pollers'][1]['disabled'])->toBeTrue()
			->and($result['pollers'][1]['requiresSync'])->toBeTrue()
			->and($result['pollers'][2]['state'])->toBe('HEARTBEAT')
			->and($json)->not->toContain('super-secret-db-pass')
			->and($json)->not->toContain('remote-secret-pass')
			->and($json)->not->toContain('poller-key.pem')
			->and($json)->not->toContain('cacti_secret_user')
			->and($json)->not->toContain('dbpass')
			->and($json)->not->toContain('dbsslkey');

		$lastQuery = end($GLOBALS['mcp_unit_state']['queries']);
		expect($lastQuery['sql'])->not->toContain('dbpass')
			->and($lastQuery['sql'])->not->toContain('dbsslkey')
			->and($lastQuery['sql'])->toContain("p.status = 2 AND p.disabled = ''");

		// Cacti POLLER_STATUS_DOWN (3) and POLLER_STATUS_HEARTBEAT (6) filter mapping.
		$registry->execute(mcp_unit_principal(7), 'cacti-list-pollers', (object) ['filter' => 'state = "DOWN"'], $audit);
		expect(end($GLOBALS['mcp_unit_state']['queries'])['sql'])->toContain('p.status = 3');
		$registry->execute(mcp_unit_principal(7), 'cacti-list-pollers', (object) ['filter' => 'state = "HEARTBEAT"'], $audit);
		expect(end($GLOBALS['mcp_unit_state']['queries'])['sql'])->toContain('p.status = 6');

		// Filtering by credential column must be rejected
		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-list-pollers', (object) ['filter' => 'dbpass = "x"'], $audit))
			->toThrow(AbilitiesError::class);
	});

	it('enforces realm and is_tree_allowed in list-trees', function () use (&$registry, &$audit) : void {
		$result = $registry->execute(mcp_unit_principal(7), 'cacti-list-trees', new stdClass(), $audit)['result'];
		expect($result['trees'])->toHaveCount(1)
			->and($result['trees'][0]['name'])->toBe('trees/10')
			->and($result['trees'][0]['displayName'])->toBe('Core Network')
			->and($result['trees'][0]['enabled'])->toBeTrue()
			->and($result['trees'][0]['locked'])->toBeFalse()
			->and($result['trees'][0]['sortType'])->toBe(1)
			->and($result['trees'][0]['sequence'])->toBe(1)
			->and($result['trees'][0]['lastModifiedTime'])->toBe('2026-11-26T01:00:00Z');

		// Metadata lookup only requested the authorized tree ID.
		$metaQuery = end($GLOBALS['mcp_unit_state']['queries']);
		expect($metaQuery['sql'])->toContain('FROM graph_tree')
			->and($metaQuery['params'])->toBe([10]);

		// User 10 with realm 4 (Trees admin) and both trees allowed sees both with enriched metadata.
		$adminResult = $registry->execute(mcp_unit_principal(10), 'cacti-list-trees', new stdClass(), $audit)['result'];
		expect($adminResult['trees'])->toHaveCount(2)
			->and($adminResult['trees'][1]['enabled'])->toBeFalse()
			->and($adminResult['trees'][1]['locked'])->toBeTrue()
			->and($adminResult['trees'][1]['sortType'])->toBe(2);

		// User 8 without realm 7 or 4 is denied.
		expect(fn () => $registry->execute(mcp_unit_principal(8), 'cacti-list-trees', new stdClass(), $audit))
			->toThrow(AbilitiesError::class);
	});

	it('enforces realm and is_graph_allowed in list-graphs', function () use (&$registry, &$audit) : void {
		$result = $registry->execute(mcp_unit_principal(7), 'cacti-list-graphs', (object) ['filter' => 'device = "devices/1"'], $audit)['result'];
		expect($result['graphs'])->toHaveCount(1)
			->and($result['graphs'][0]['name'])->toBe('graphs/101')
			->and($result['graphs'][0]['device'])->toBe('devices/1')
			->and($result['graphs'][0]['graphTemplate'])->toBe('graphTemplates/5')
			->and((string) json_encode($result))->not->toContain('Secret Host');

		$graphQueries = array_values(array_filter(
			$GLOBALS['mcp_unit_state']['queries'],
			fn (array $q) => ($q['fn'] ?? '') === 'get_allowed_graphs'
		));
		expect(end($graphQueries)['where'])->toBe('gl.host_id = 1');

		$metaQuery = end($GLOBALS['mcp_unit_state']['queries']);
		expect($metaQuery['sql'])->toContain('FROM graph_local AS gl')
			->and($metaQuery['params'])->toBe([101]);

		expect(fn () => $registry->execute(mcp_unit_principal(8), 'cacti-list-graphs', new stdClass(), $audit))
			->toThrow(AbilitiesError::class);
	});

	it('scopes list-data-sources to allowed devices and excludes secrets', function () use (&$registry, &$audit) : void {
		$result = $registry->execute(mcp_unit_principal(7), 'cacti-list-data-sources', (object) ['filter' => 'active = true'], $audit)['result'];
		$json   = (string) json_encode($result);

		expect($result['dataSources'])->toHaveCount(1)
			->and($result['dataSources'][0]['name'])->toBe('dataSources/501')
			->and($result['dataSources'][0]['device'])->toBe('devices/1')
			->and($result['dataSources'][0]['active'])->toBeTrue()
			->and($json)->not->toContain('Unauthorized Host')
			->and($json)->not->toContain('secret-snmp-community-value');

		$lastQuery = end($GLOBALS['mcp_unit_state']['queries']);
		expect($lastQuery['sql'])->not->toContain('data_input_data')
			->and($lastQuery['params'])->toBe([1]);

		// A user with realm 3 but zero permitted devices gets an empty page without querying data_local.
		$GLOBALS['mcp_unit_state']['devices'][7] = [];
		$GLOBALS['mcp_unit_state']['queries']    = [];
		$empty = $registry->execute(mcp_unit_principal(7), 'cacti-list-data-sources', new stdClass(), $audit)['result'];
		expect($empty)->toBe(['dataSources' => [], 'nextPageToken' => null]);
		$sqlQueries = array_filter($GLOBALS['mcp_unit_state']['queries'], fn (array $q) => isset($q['sql']) && str_contains($q['sql'], 'data_local'));
		expect($sqlQueries)->toBe([]);
	});

	it('filters and redacts secrets in get-clog and enforces view-logs realm', function () use (&$registry, &$audit, &$tempDir) : void {
		$logFile = $tempDir . '/cacti.log';
		file_put_contents($logFile, implode("\n", [
			'2026-11-26 10:00:00 - SYSTEM STATS: Time:1.2',
			'2026-11-26 10:01:00 - CMDPHP ERROR: Auth failed password="my-db-password" token=cmcp_pat_' . str_repeat('a', 64),
			'2026-11-26 10:02:00 - CMDPHP ERROR: Header Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.secret',
			'2026-11-26 10:03:00 - CMDPHP WARNING: Connecting mysql://cacti:urlsecret@db.internal/cacti community=public123',
			'2026-11-26 10:04:00 - CMDPHP ERROR: SNMP timeout on host 10.0.0.5',
		]) . "\n");
		$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = $logFile;

		// Severity + limit filtering + redaction
		$errors = $registry->execute(mcp_unit_principal(7), 'cacti-get-clog', (object) ['severity' => 'ERROR', 'lines' => 2], $audit)['result'];
		$json   = (string) json_encode($errors);

		expect($errors['count'])->toBe(2)
			->and($errors['truncated'])->toBeTrue()
			->and($errors['lines'][1])->toContain('SNMP timeout')
			->and($json)->not->toContain('eyJhbGciOiJIUzI1NiJ9')
			->and($json)->not->toContain($logFile);

		// Full tail redaction check across all secret patterns
		$all     = $registry->execute(mcp_unit_principal(7), 'cacti-get-clog', (object) ['lines' => 10], $audit)['result'];
		$allText = implode("\n", $all['lines']);
		expect($all['count'])->toBe(5)
			->and($all['truncated'])->toBeFalse()
			->and($allText)->not->toContain('my-db-password')
			->and($allText)->not->toContain('cmcp_pat_')
			->and($allText)->not->toContain('eyJhbGciOiJIUzI1NiJ9')
			->and($allText)->not->toContain('urlsecret')
			->and($allText)->not->toContain('public123')
			->and($allText)->toContain('[redacted]');

		// Search filter is case-insensitive plain substring and runs after redaction (no secret oracle)
		$searched = $registry->execute(mcp_unit_principal(7), 'cacti-get-clog', (object) ['search' => 'snmp timeout'], $audit)['result'];
		expect($searched['count'])->toBe(1);
		$secretOracle = $registry->execute(mcp_unit_principal(7), 'cacti-get-clog', (object) ['search' => 'my-db-password'], $audit)['result'];
		expect($secretOracle['count'])->toBe(0);

		// Whitespace-separated quoted secrets are redacted
		expect(mcp_redact_log_line('DB_Pass "space secret" host=db'))->not->toContain('space secret');

		// Whitespace-only orderBy falls back cleanly to default ordering
		$wsOrder = $registry->execute(mcp_unit_principal(7), 'cacti-list-sites', (object) ['orderBy' => '   '], $audit)['result'];
		expect($wsOrder['sites'])->toHaveCount(2);

		// Realm 18 (Log Administration) also permitted
		$adminLog = $registry->execute(mcp_unit_principal(9), 'cacti-get-clog', (object) ['lines' => 1], $audit)['result'];
		expect($adminLog['count'])->toBe(1);

		// User without realm 18 or 19 is denied
		expect(fn () => $registry->execute(mcp_unit_principal(8), 'cacti-get-clog', new stdClass(), $audit))
			->toThrow(AbilitiesError::class);
	});

	it('returns LOG_UNAVAILABLE for missing log file in get-clog', function () use (&$registry, &$audit, &$tempDir) : void {
		$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = $tempDir . '/does-not-exist.log';

		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-get-clog', new stdClass(), $audit))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->status)->toBe('FAILED_PRECONDITION')
					->and($error->reason)->toBe('LOG_UNAVAILABLE');
			});
	});

	it('rejects mismatched filter page tokens across list abilities', function () use (&$registry, &$audit) : void {
		$first = $registry->execute(mcp_unit_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1], $audit)['result'];
		expect($first['nextPageToken'])->toBeString();

		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-list-sites', (object) ['pageSize' => 1, 'pageToken' => $first['nextPageToken'], 'filter' => 'country = "US"'], $audit))
			->toThrow(function (AbilitiesError $error) : void {
				expect($error->reason)->toBe('INVALID_PAGE_TOKEN');
			});
	});

	it('propagates enumeration and enrichment failures instead of returning empty pages', function () use (&$registry, &$audit) : void {
		// Device list and single-device lookup throw RuntimeException when get_allowed_devices() returns false.
		$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_devices'] = fn () => false;

		foreach (['cacti-list-devices', 'cacti-list-data-sources'] as $ability) {
			expect(fn () => $registry->execute(mcp_unit_principal(7), $ability, new stdClass(), $audit))
				->toThrow(RuntimeException::class, 'Device query failed');
		}

		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-get-device', (object) ['name' => 'devices/1'], $audit))
			->toThrow(RuntimeException::class, 'Device query failed');

		// Multi-batch mcp_allowed_device_ids() throws when a later batch fails instead of returning partial IDs.
		$batchCalls = 0;
		$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_devices'] = function () use (&$batchCalls) : array|false {
			$batchCalls++;

			if ($batchCalls === 1) {
				return array_map(fn (int $i) => ['id' => (string) $i], range(1, 1000));
			}

			return false;
		};

		expect(fn () => mcp_allowed_device_ids(7))
			->toThrow(RuntimeException::class, 'Device query failed');
		unset($GLOBALS['mcp_unit_state']['callbacks']['get_allowed_devices']);

		// Tree and graph enumeration failures propagate.
		$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_trees'] = fn () => false;
		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-list-trees', new stdClass(), $audit))
			->toThrow(RuntimeException::class, 'Tree query failed');
		unset($GLOBALS['mcp_unit_state']['callbacks']['get_allowed_trees']);

		$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_graphs'] = fn () => false;
		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-list-graphs', new stdClass(), $audit))
			->toThrow(RuntimeException::class, 'Graph query failed');
		unset($GLOBALS['mcp_unit_state']['callbacks']['get_allowed_graphs']);

		// Tree and graph metadata enrichment failures propagate.
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = fn (string $sql) => str_contains($sql, 'FROM graph_tree') ? false : [];
		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-list-trees', new stdClass(), $audit))
			->toThrow(RuntimeException::class, 'Tree metadata query failed');

		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = fn (string $sql) => str_contains($sql, 'FROM graph_local') ? false : [];
		expect(fn () => $registry->execute(mcp_unit_principal(7), 'cacti-list-graphs', new stdClass(), $audit))
			->toThrow(RuntimeException::class, 'Graph metadata query failed');
		unset($GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared']);

		// Empty enrichment lists return empty without querying.
		expect(mcp_enrich_tree_rows([]))->toBe([])
			->and(mcp_enrich_graph_rows([]))->toBe([]);
	});

	it('redacts PEM private key blocks, mixed quotes, and truncates UTF-8 cleanly in clog', function () use (&$registry, &$audit, &$tempDir) : void {
		// Mixed-quoted assignment and whitespace-separated credential values are fully redacted.
		expect(mcp_redact_log_line('DB_PASS=alpha"bravo charlie"'))->toBe('DB_PASS=[redacted]')
			->and(mcp_redact_log_line('DB_PASS=alpha"bravo charlie"delta host=db'))->toBe('DB_PASS=[redacted] host=db')
			->and(mcp_redact_log_line("DB_PASS=alpha'bravo \"charlie\"'delta; host=db"))->toBe('DB_PASS=[redacted]; host=db')
			->and(mcp_redact_log_line('DB_PASS=alpha"unclosed secret tail'))->toBe('DB_PASS=[redacted]')
			->and(mcp_redact_log_line('password alpha"bravo charlie" host=db'))->toBe('password [redacted] host=db')
			->and(mcp_redact_log_line("password alpha'unclosed secret tail"))->toBe('password [redacted]');

		// Wholly-quoted and plain unquoted cases remain unchanged.
		expect(mcp_redact_log_line('DB_PASS="alpha bravo"'))->toBe('DB_PASS="[redacted]"')
			->and(mcp_redact_log_line('DB_PASS=alpha'))->toBe('DB_PASS=[redacted]');

		// Inline complete, unclosed, and trailing PEM private key markers are redacted.
		expect(mcp_redact_log_line('key=-----BEGIN PRIVATE KEY-----MIIEvQIBADAN-----END PRIVATE KEY-----')) // gitleaks:allow
			->toBe('key=[redacted]')
			->and(mcp_redact_log_line('2026-11-26 10:00:00 - ERROR -----BEGIN RSA PRIVATE KEY-----'))
			->toBe('2026-11-26 10:00:00 - ERROR [redacted]')
			->and(mcp_redact_log_line('trailingBase64==-----END EC PRIVATE KEY-----'))
			->toBe('[redacted]');

		// Multi-line PEM private key block inside window is redacted completely including body lines.
		$logFile = $tempDir . '/pem.log';
		file_put_contents($logFile, implode("\n", [
			'2026-11-26 10:00:00 - INFO before key',
			'-----BEGIN PRIVATE KEY-----', // gitleaks:allow
			'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQCsecretBodyOne', // gitleaks:allow
			'QWERTYUIOPASDFGHJKLZXCVBNM1234567890secretBodyTwo==',
			'-----END PRIVATE KEY-----',
			'2026-11-26 10:00:01 - INFO after key',
		]) . "\n");
		$GLOBALS['mcp_unit_state']['settings']['path_cactilog'] = $logFile;

		$full     = $registry->execute(mcp_unit_principal(7), 'cacti-get-clog', (object) ['lines' => 20], $audit)['result'];
		$fullText = implode("\n", $full['lines']);
		expect($fullText)->toContain('before key')
			->and($fullText)->toContain('after key')
			->and($fullText)->not->toContain('BEGIN PRIVATE KEY')
			->and($fullText)->not->toContain('END PRIVATE KEY')
			->and($fullText)->not->toContain('secretBodyOne')
			->and($fullText)->not->toContain('secretBodyTwo');

		// Search cannot act as an oracle against PEM body lines.
		$oracle = $registry->execute(mcp_unit_principal(7), 'cacti-get-clog', (object) ['search' => 'secretBodyOne'], $audit)['result'];
		expect($oracle['count'])->toBe(0);

		// Block whose BEGIN header precedes the maxBytes tail window is still redacted in full.
		$windowTail = mcp_read_clog_tail($logFile, 20, 'ALL', '', 130);
		$windowText = implode("\n", $windowTail['lines']);
		expect($windowTail['truncated'])->toBeTrue()
			->and($windowText)->toContain('after key')
			->and($windowText)->not->toContain('secretBodyOne')
			->and($windowText)->not->toContain('secretBodyTwo')
			->and($windowText)->not->toContain('END PRIVATE KEY');

		// Unclosed PEM block (missing END footer) fails closed through EOF, and single-line PEM in file does not leak into following lines.
		$unclosedLog = $tempDir . '/pem_unclosed.log';
		file_put_contents($unclosedLog, implode("\n", [
			'2026-11-26 10:00:00 - INFO inline -----BEGIN PRIVATE KEY-----abc-----END PRIVATE KEY-----', // gitleaks:allow
			'2026-11-26 10:00:01 - INFO ok',
			"-----BEGIN PRI\u{200B}VATE KEY-----",
			'unclosedSecretBodyLine999',
		]) . "\n");
		$unclosedRes  = mcp_read_clog_tail($unclosedLog, 10);
		$unclosedText = implode("\n", $unclosedRes['lines']);
		expect($unclosedText)->toContain('INFO inline [redacted]')
			->and($unclosedText)->toContain('INFO ok')
			->and($unclosedText)->not->toContain('unclosedSecretBodyLine999');

		// UTF-8 byte truncation never splits 2-, 3-, or 4-byte characters and encodes cleanly to JSON.
		$cases = [
			str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 1) . 'é',
			str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 2) . '€',
			str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 3) . '😀',
			str_repeat('a', MCP_CLOG_MAX_LINE_LENGTH - 2) . 'é' . 'x',
		];

		foreach ($cases as $utf8Line) {
			$redacted = mcp_redact_log_line($utf8Line);
			expect(mb_check_encoding($redacted, 'UTF-8'))->toBeTrue()
				->and(json_encode($redacted, JSON_THROW_ON_ERROR))->toBeString()
				->and($redacted)->toEndWith('...')
				->and(strlen($redacted))->toBeLessThanOrEqual(MCP_CLOG_MAX_LINE_LENGTH + 3);
		}

		expect(mcp_utf8_byte_truncate('abc', 0))->toBe('')
			->and(mcp_utf8_byte_truncate('abc', 10))->toBe('abc')
			->and(mcp_utf8_byte_truncate("\x80\x80\x80", 2))->toBe('');
	});
});
