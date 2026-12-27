<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

declare(strict_types=1);

/** Run a built-in as $user and return its result. */
function mcp_monitoring_run(string $id, array $args = [], int $user = 7) : array {
	return mcp_registry()->execute(mcp_unit_principal($user), $id, (object) $args, static function () : void {})['result'];
}

/** The reason of the AbilitiesError that $call raises. */
function mcp_monitoring_reason(callable $call) : string {
	try {
		$call();
	} catch (AbilitiesError $error) {
		return $error->reason;
	}

	return 'no error';
}

/** Give graph 101 $series drawn items and RRD files as local_data_id => [last update, step, [[steps, rows], ...]]. */
function mcp_monitoring_files(int $series, array $files) : void {
	$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared']  = static fn () => (string) $series;
	$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = static fn (string $sql) => str_contains($sql, 'dtr.local_data_id')
		? array_map(fn (int $id) => ['local_data_id' => (string) $id], array_keys($files))
		: [];
	$GLOBALS['mcp_unit_rrd_info'] = array_map(fn (array $file) => [
		'last_update' => (string) $file[0],
		'step'        => (string) $file[1],
		'rra'         => array_map(fn (array $rra) => ['pdp_per_row' => (string) $rra[0], 'rows' => (string) $rra[1]], $file[2]),
	], $files);
}

/** The first recorded query on $table, with its whitespace collapsed. */
function mcp_monitoring_sql(string $table) : string {
	$sql = array_filter(array_column($GLOBALS['mcp_unit_state']['queries'], 'sql'), fn (string $q) => str_contains($q, "FROM $table"));

	return (string) preg_replace('/\s+/', ' ', reset($sql) ?: '');
}

/** A thold_data row in alert; $values overrides columns. */
function mcp_monitoring_threshold(array $values = []) : array {
	return $values + [
		'id' => '9', 'name_cache' => 'Router1 - Traffic In', 'local_graph_id' => '101', 'host_id' => '1', 'thold_type' => '0',
		'lastread' => '950', 'lastchanged' => '2026-11-26 00:30:00', 'acknowledgment' => '',
		'thold_alert' => '2', 'thold_hi' => '900', 'thold_low' => '', 'thold_fail_count' => '3', 'thold_fail_trigger' => '2',
		'thold_warning_hi' => '800', 'thold_warning_low' => '', 'thold_warning_fail_count' => '0', 'thold_warning_fail_trigger' => '2',
		'time_hi' => '', 'time_low' => '', 'time_fail_trigger' => '0', 'time_warning_hi' => '', 'time_warning_low' => '',
		'time_warning_fail_trigger' => '0', 'bl_alert' => '0', 'bl_fail_count' => '0', 'bl_fail_trigger' => '0',
	];
}

beforeEach(function () : void {
	date_default_timezone_set('UTC');
	mcp_unit_reset_state();
	$GLOBALS['config'] = ['cacti_version' => '1.2.31', 'base_path' => '/tmp', 'library_path' => __DIR__ . '/../fixtures'];
	$GLOBALS['mcp_unit_state']['realms'] = [7 => [3, 7, 15, 19], 8 => [], 9 => [5], 11 => [3], 12 => [7]];
	$GLOBALS['mcp_unit_state']['graphs'] = [[
		'local_graph_id' => '101', 'title_cache' => 'Router1 - Traffic', 'host_id' => '1', 'description' => 'Router1',
	]];
	$GLOBALS['mcp_unit_state']['enabled_plugins'] = ['mcp' => true, 'thold' => false];
	$GLOBALS['mcp_unit_state']['settings']        = [
		'poller_enabled' => 'on', 'poller_interval' => '300', 'cron_interval' => '300', 'poller_lastrun_1' => (string) time(),
	];
	$GLOBALS['mcp_unit_xport']    = null;
	$GLOBALS['mcp_unit_rrd_info'] = [];
	mcp_exposure_map(true);
});

describe('cacti-get-graph-data', function () : void {
	beforeEach(function () : void {
		$rows = [];

		foreach ([10.0, 30.0, 'NaN', 50.0, 20.0, 'NaN'] as $i => $value) {
			$rows[$i + 1] = ['timestamp' => 1764115200 + $i * 300, 'col1' => $value, 'col2' => 'NaN'];
		}
		$GLOBALS['mcp_unit_xport'] = [
			'meta' => [
				'start' => 1764115200, 'end' => 1764116700, 'step' => 300, 'rows' => 6, 'columns' => 2,
				'legend' => ['col1' => "Inbound\x07", 'col2' => ''], 'vertical_label' => 'bits per second',
			],
			'data' => $rows,
		];
	});

	it('compares adjacent windows and does not invent values for an empty series', function () : void {
		$data = mcp_monitoring_run('cacti-compare-graph-data', ['name' => 'graphs/101', 'hours' => 2, 'endTime' => '2025-11-26T02:00:00Z']);
		expect($data['series'][0]['change'])->toEqual(0)
			->and($data['series'][1]['changePercent'])->toBeNull()
			->and($GLOBALS['mcp_unit_xport_call']['options']['graph_end'])->toBe(1764115200);
	});

	it('forecasts over gaps with the actual elapsed time and rejects a nonpositive capacity', function () : void {
		$data = mcp_monitoring_run('cacti-forecast-capacity', ['name' => 'graphs/101', 'capacity' => 100]);
		expect($data['series'][0]['state'])->toBe('PROJECTED')
			->and($data['series'][0]['ratePerHour'])->toEqualWithDelta(48, 0.001)
			->and($data['series'][1]['state'])->toBe('INSUFFICIENT_DATA');
		expect(fn () => mcp_monitoring_run('cacti-forecast-capacity', ['name' => 'graphs/101', 'capacity' => 0]))->toThrow(AbilitiesError::class);
	});

	it('summarises each series and leaves gaps out of the numbers', function () : void {
		$data = mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'points' => 3]);

		expect($data['graph'])->toBe('graphs/101')
			->and($data['title'])->toBe('Router1 - Traffic')
			->and($data['device'])->toBe('devices/1')
			->and($data['verticalLabel'])->toBe('bits per second')
			->and($data['stepSeconds'])->toBe(300)
			->and($data['truncated'])->toBeFalse()
			->and($data['series'])->toHaveCount(2)
			->and($data['series'][0])->toBe([
				'name'        => 'col1',
				'label'       => 'Inbound',
				'minimum'     => 10.0,
				'minimumTime' => '2025-11-26T00:00:00Z',
				'maximum'     => 50.0,
				'maximumTime' => '2025-11-26T00:15:00Z',
				'average'     => 27.5,
				'latest'      => 20.0,
				'latestTime'  => '2025-11-26T00:20:00Z',
				'valueCount'  => 4,
				'gapCount'    => 2,
				'points'      => [
					['time' => '2025-11-26T00:00:00Z', 'average' => 20.0],
					['time' => '2025-11-26T00:10:00Z', 'average' => 50.0],
					['time' => '2025-11-26T00:20:00Z', 'average' => 20.0],
				],
			]);
	});

	it('reports a series without any value as null, not as zero', function () : void {
		$series = mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'points' => 1])['series'][1];

		expect($series['label'])->toBe('col2')
			->and($series['minimum'])->toBeNull()
			->and($series['average'])->toBeNull()
			->and($series['latestTime'])->toBeNull()
			->and($series['valueCount'])->toBe(0)
			->and($series['gapCount'])->toBe(6)
			->and($series['points'])->toBe([['time' => '2025-11-26T00:00:00Z', 'average' => null]]);
	});

	it('returns no more points than there are rows, and none when asked for none', function () : void {
		$many = mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'points' => 200]);
		$none = mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'points' => 0]);

		expect($many['series'][0]['points'])->toHaveCount(6)
			->and($none['series'][0]['points'])->toBe([]);
	});

	it('asks Cacti for the requested range as the token owner', function () : void {
		mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'hours' => 6, 'endTime' => '2025-11-26T02:00:00+01:00']);

		expect($GLOBALS['mcp_unit_xport_call'])->toBe([
			'graph' => 101, 'rra' => 0, 'user' => 7,
			'options' => ['graph_start' => 1764118800 - 21600, 'graph_end' => 1764118800, 'export_csv' => true],
		]);
	});

	it('defaults to the last 24 hours and does not read past now', function () : void {
		$before = time();
		mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101']);
		$options = $GLOBALS['mcp_unit_xport_call']['options'];

		expect($options['graph_end'])->toBeGreaterThanOrEqual($before)
			->and($options['graph_end'] - $options['graph_start'])->toBe(86400);

		mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'endTime' => '2100-01-01T00:00:00Z']);
		expect($GLOBALS['mcp_unit_xport_call']['options']['graph_end'])->toBeLessThanOrEqual(time());
	});

	it('caps the number of series and says so', function () : void {
		$meta            = &$GLOBALS['mcp_unit_xport']['meta'];
		$meta['columns'] = MCP_GRAPH_SERIES_MAX + 1;
		$data            = mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101']);

		expect($data['series'])->toHaveCount(MCP_GRAPH_SERIES_MAX)->and($data['truncated'])->toBeTrue();
	});

	it('refuses a graph the user cannot see without running RRDtool', function () : void {
		$GLOBALS['mcp_unit_state']['graphs'] = [];
		$GLOBALS['mcp_unit_xport_call']      = null;

		expect(mcp_monitoring_reason(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/102'])))->toBe('GRAPH_NOT_FOUND')
			->and($GLOBALS['mcp_unit_xport_call'])->toBeNull();
	});

	it('explains missing data instead of returning an empty graph', function (mixed $xport) : void {
		$GLOBALS['mcp_unit_xport'] = $xport;

		expect(mcp_monitoring_reason(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101'])))->toBe('GRAPH_DATA_UNAVAILABLE');
	})->with([
		'no result'       => [false],
		'an error string' => ['GRAPH ACCESS DENIED'],
		'no rows'         => [['meta' => ['start' => 1, 'end' => 2, 'step' => 300, 'rows' => 0, 'columns' => 0], 'data' => []]],
	]);

	it('rejects invalid arguments', function (array $args) : void {
		expect(mcp_monitoring_reason(fn () => mcp_monitoring_run('cacti-get-graph-data', $args)))->toBe('INVALID_ARGUMENTS');
	})->with([
		'no name'         => [[]],
		'another type'    => [['name' => 'devices/1']],
		'zero hours'      => [['name' => 'graphs/101', 'hours' => 0]],
		'over a year'     => [['name' => 'graphs/101', 'hours' => 8785]],
		'too many points' => [['name' => 'graphs/101', 'points' => 201]],
		'free-form time'  => [['name' => 'graphs/101', 'endTime' => 'yesterday']],
		'impossible date' => [['name' => 'graphs/101', 'endTime' => '2026-02-31T00:00:00Z']],
		'before 1970'     => [['name' => 'graphs/101', 'endTime' => '1969-01-01T00:00:00Z']],
	]);

	it('needs the realm that shows graphs; managing them is not enough', function () : void {
		expect(mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101'], 12)['graph'])->toBe('graphs/101')
			->and(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101'], 9))->toThrow(AbilitiesError::class)
			->and(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101'], 11))->toThrow(AbilitiesError::class);
	});

	it('leaves out rows whose polls are not in yet, but keeps older gaps', function () : void {
		$now  = time();
		$rows = [];

		foreach ([[-1000, 5.0], [-700, 'NaN'], [-400, 7.0], [-100, 'NaN'], [200, 'NaN']] as [$offset, $value]) {
			$rows[] = ['timestamp' => $now + $offset, 'col1' => $value];
		}
		$GLOBALS['mcp_unit_xport']['data']            = $rows;
		$GLOBALS['mcp_unit_xport']['meta']['columns'] = 1;
		$data = mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101']);

		expect($data['series'][0]['valueCount'])->toBe(2)
			->and($data['series'][0]['gapCount'])->toBe(1)
			->and($data['endTime'])->toBe(gmdate('Y-m-d\TH:i:s\Z', $now - 400));
	});

	it('counts drawn series that Cacti did not export', function () : void {
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = static fn () => '3';

		expect(mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101'])['omittedSeriesCount'])->toBe(1);
	});

	it('counts every item type that draws a series', function () : void {
		mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101']);

		// LINE1 to LINE3, AREA, STACK and LINE:STACK in Cacti's global_constants.php.
		expect(implode("\n", array_column($GLOBALS['mcp_unit_state']['queries'], 'sql')))->toContain('graph_type_id IN (4, 5, 6, 7, 8, 20)');
	});

	it('refuses a range that would not fit in memory and says what would', function () : void {
		// Five-minute data kept for a year, next to a daily archive kept for longer.
		mcp_monitoring_files(2, [5 => [time(), 300, [[1, 105408], [288, 1000]]]]);
		$GLOBALS['mcp_unit_xport_call'] = null;
		$run = fn (int $hours, string $end = '') => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'hours' => $hours] + ($end === '' ? [] : ['endTime' => $end]));

		expect(fn () => $run(8760))->toThrow(AbilitiesError::class, 'at most 2083 hours')
			->and(mcp_monitoring_reason(fn () => $run(8760)))->toBe('TIME_RANGE_TOO_LARGE')
			->and($GLOBALS['mcp_unit_xport_call'])->toBeNull()
			->and($run(2083)['graph'])->toBe('graphs/101')
			// Only the daily archive reaches this far back, so a whole year of it is small.
			->and($run(8760, gmdate('Y-m-d\TH:i:s\Z', time() - 400 * 86400))['graph'])->toBe('graphs/101');
	});

	it('estimates the step RRDtool exports at', function (array $files, int $age, int $step) : void {
		mcp_monitoring_files(1, array_map(fn (array $file) => [time() - $file[0], $file[1], $file[2]], $files));

		expect(mcp_graph_step(mcp_graph_archives(101), time() - $age))->toBe($step);
	})->with([
		'finest archive that covers'   => [[5 => [0, 60, [[1, 1000], [5, 1000]]]], 50000, 60],
		'coarser one further back'     => [[5 => [0, 60, [[1, 1000], [5, 1000]]]], 200000, 300],
		'none covers'                  => [[5 => [0, 60, [[1, 1000], [5, 1000]]]], 900000, 60],
		'fine one of a file gone stale' => [[5 => [150000, 60, [[1, 1000], [5, 1000]]]], 200000, 60],
		'archives not multiples'       => [[5 => [0, 300, [[2, 100000], [3, 100000]]], 6 => [0, 600, [[1, 100000]]]], 86400, 300],
		'two files with other steps'   => [[5 => [0, 420, [[1, 100000]]], 6 => [0, 300, [[1, 100000]]]], 86400, 60],
	]);

	it('advises a range that it then accepts', function () : void {
		mcp_monitoring_files(2, [5 => [time(), 60, [[1, 129600], [5, 105408]]]]);

		expect(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'hours' => 8760]))
			->toThrow(AbilitiesError::class, 'at most 416 hours')
			->and(mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'hours' => 416])['graph'])->toBe('graphs/101');
	});

	it('never advises zero hours', function () : void {
		mcp_monitoring_files(300, [5 => [time(), 10, [[1, 100000]]]]);

		expect(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101']))->toThrow(AbilitiesError::class, 'too many series');
	});

	it('leaves a missing file to the export', function () : void {
		mcp_monitoring_files(2, [5 => [time(), 300, [[1, 105408]]]]);
		$GLOBALS['mcp_unit_rrd_info'] = [];

		expect(mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101', 'hours' => 8760])['graph'])->toBe('graphs/101');
	});

	it('fails when the data source lookup fails', function () : void {
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = static fn (string $sql) => str_contains($sql, 'dtr.local_data_id') ? false : [];

		expect(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101']))->toThrow(RuntimeException::class, 'Data source query failed');
	});

	it('fails when the graph lookup fails', function () : void {
		$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_graphs'] = static fn () => false;

		expect(fn () => mcp_monitoring_run('cacti-get-graph-data', ['name' => 'graphs/101']))->toThrow(RuntimeException::class, 'Graph query failed');
	});
});

describe('cacti-get-problems', function () : void {
	it('reports an idle system with nothing wrong and names what it did not check', function () : void {
		$data = mcp_monitoring_run('cacti-get-problems');

		expect($data['devices'])->toBe([])
			->and($data['pollers'])->toBe([])
			->and($data['thresholds'])->toBe([])
			->and($data['truncated'])->toBe([])
			->and($data['notChecked'])->toBe([['check' => 'thresholds', 'reason' => 'NOT_INSTALLED']])
			->and($data['polling']['enabled'])->toBeTrue()
			->and($data['polling']['late'])->toBeFalse()
			->and($data['checkTime'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');
	});

	it('flags polling that stopped', function (string $enabled, int $age, bool $late, string $cron = '300') : void {
		$GLOBALS['mcp_unit_state']['settings']['cron_interval']    = $cron;
		$GLOBALS['mcp_unit_state']['settings']['poller_enabled']   = $enabled;
		$GLOBALS['mcp_unit_state']['settings']['poller_lastrun_1'] = $age < 0 ? '' : (string) (time() - $age);
		$polling = mcp_monitoring_run('cacti-get-problems')['polling'];

		expect($polling['enabled'])->toBe($enabled === 'on')->and($polling['late'])->toBe($late);
	})->with([
		'on time'          => ['on', 400, false],
		'two runs missed'  => ['on', 700, true],
		'never ran'        => ['on', -1, true],
		'off and overdue'  => ['', 700, true],
		'slower cron job'  => ['on', 700, false, '600'],
	]);

	it('lists enabled devices that are not up, newest failure first', function () : void {
		$GLOBALS['mcp_unit_state']['devices'][7] = [[
			'id' => '4', 'description' => "Edge\x07 4", 'hostname' => 'e4.example', 'status' => '1', 'site_id' => '2',
			'status_last_error' => 'Host did not respond', 'status_fail_date' => '2026-11-26 00:00:00', 'snmp_community' => 'private-fixture',
		]];
		$data = mcp_monitoring_run('cacti-get-problems');
		$call = array_values(array_filter($GLOBALS['mcp_unit_state']['queries'], fn (array $q) => ($q['fn'] ?? '') === 'get_allowed_devices'))[0];

		expect($data['devices'])->toBe([[
			'name' => 'devices/4', 'displayName' => 'Edge 4', 'hostname' => 'e4.example', 'state' => 'DOWN', 'site' => 'sites/2',
			'lastError' => 'Host did not respond', 'failTime' => '2026-11-26T00:00:00Z',
		]])
			->and($call['where'])->toBe("IFNULL(h.disabled, '') <> 'on' AND h.status IN (1, 2, 4)")
			->and($call['order'])->toBe('h1.status_fail_date DESC, h1.id ASC')
			->and($call['limit'])->toBe('0,26')
			->and($call['user'])->toBe(7);
	});

	it('cuts each list at the limit and names the list', function () : void {
		$GLOBALS['mcp_unit_state']['devices'][7] = array_map(
			fn (int $id) => ['id' => (string) $id, 'description' => "d$id", 'hostname' => 'h', 'status' => '1'],
			[1, 2, 3]
		);
		$data = mcp_monitoring_run('cacti-get-problems', ['limit' => 2]);

		expect($data['devices'])->toHaveCount(2)->and($data['truncated'])->toBe(['devices'])
			// Exactly as many as the limit is a complete list.
			->and(mcp_monitoring_run('cacti-get-problems', ['limit' => 3])['truncated'])->toBe([]);
	});

	it('lists data collectors that are down, recovering or silent', function () : void {
		$GLOBALS['mcp_unit_state']['pollers'] = [
			['id' => '2', 'name' => 'Edge', 'hostname' => 'p2', 'status' => '3', 'last_status' => '2026-11-26 00:00:00', 'silent' => '0'],
			['id' => '3', 'name' => 'Quiet', 'hostname' => 'p3', 'status' => '2', 'last_status' => null, 'silent' => '1'],
		];
		$data = mcp_monitoring_run('cacti-get-problems');

		expect($data['pollers'])->toBe([
			['name' => 'pollers/2', 'displayName' => 'Edge', 'hostname' => 'p2', 'state' => 'DOWN', 'lastStatusTime' => '2026-11-26T00:00:00Z'],
			['name' => 'pollers/3', 'displayName' => 'Quiet', 'hostname' => 'p3', 'state' => 'HEARTBEAT', 'lastStatusTime' => null],
		]);

		$silent = 'IFNULL(UNIX_TIMESTAMP() - UNIX_TIMESTAMP(p.last_status), ' . PHP_INT_MAX . ') > 310';
		expect(mcp_monitoring_sql('poller AS p'))
			->toContain("WHERE IFNULL(p.disabled, '') <> 'on' AND (p.status IN (3, 5, 6) OR (p.status <> 0 AND $silent)) ORDER BY p.id ASC");
	});

	it('checks only what the user may see', function () : void {
		$devicesOnly = mcp_monitoring_run('cacti-get-problems', [], 11);
		$graphsOnly  = mcp_monitoring_run('cacti-get-problems', [], 12);

		expect($devicesOnly['notChecked'])->toContain(['check' => 'pollers', 'reason' => 'PERMISSION_DENIED'])
			->and($graphsOnly['notChecked'])->toContain(['check' => 'devices', 'reason' => 'PERMISSION_DENIED'])
			->and(fn () => mcp_monitoring_run('cacti-get-problems', [], 8))->toThrow(AbilitiesError::class);

		$sql = implode("\n", array_column($GLOBALS['mcp_unit_state']['queries'], 'sql'));
		expect($sql)->not->toContain('FROM poller AS p');
	});

	it('fails when a device query fails', function () : void {
		$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_devices'] = static fn () => false;

		expect(fn () => mcp_monitoring_run('cacti-get-problems'))->toThrow(RuntimeException::class, 'Device query failed');
	});
});

describe('cacti-get-problems with thold', function () : void {
	beforeEach(function () : void {
		$GLOBALS['mcp_unit_state']['enabled_plugins']['thold'] = true;
		$GLOBALS['mcp_unit_state']['realms'][7][]              = 142;
		$GLOBALS['mcp_unit_thresholds']                        = [mcp_monitoring_threshold()];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = static function (string $sql, array $params) : array|false {
			if (str_contains($sql, 'FROM plugin_realms')) {
				return $params === ['thold', 'thold_graph.php', 'thold.php'] ? [['id' => '42']] : [];
			}

			if (str_contains($sql, 'FROM thold_data')) {
				$rows = $GLOBALS['mcp_unit_thresholds'];

				return $rows === false ? false : array_slice($rows, (int) preg_replace('/.* OFFSET /s', '', $sql), MCP_THRESHOLD_BATCH);
			}

			return [];
		};
	});

	it('lists a threshold in alert with its graph and limits', function () : void {
		$data = mcp_monitoring_run('cacti-get-problems');

		expect($data['notChecked'])->toBe([])
			->and($data['thresholds'])->toBe([[
				'name' => 'thresholds/9', 'displayName' => 'Router1 - Traffic In', 'severity' => 'ALERT', 'direction' => 'HIGH',
				'graph' => 'graphs/101', 'device' => 'devices/1', 'currentValue' => '950', 'highLimit' => '900', 'lowLimit' => null,
				'changeTime' => '2026-11-26T00:30:00Z',
			]]);
	});

	it('grades a threshold as thold does', function (array $values, string $severity, ?string $direction) : void {
		$threshold = mcp_threshold_problem(mcp_monitoring_threshold($values));

		expect([$threshold['severity'], $threshold['direction']])->toBe([$severity, $direction]);
	})->with([
		'breach not yet alerting'   => [['thold_fail_count' => '1'], 'PENDING', 'HIGH'],
		'warning'                   => [['thold_fail_count' => '0', 'thold_warning_fail_count' => '2'], 'WARNING', 'HIGH'],
		'warning limits only'       => [['thold_hi' => '', 'thold_warning_fail_count' => '2'], 'WARNING', 'HIGH'],
		'time based, low'           => [['thold_type' => '2', 'thold_alert' => '1', 'time_low' => '5', 'time_fail_trigger' => '3'], 'ALERT', 'LOW'],
		'time based, not enough'    => [['thold_type' => '2', 'time_hi' => '5', 'time_fail_trigger' => '9'], 'PENDING', 'HIGH'],
		'baseline'                  => [['thold_type' => '1', 'bl_alert' => '1', 'bl_fail_count' => '2', 'bl_fail_trigger' => '2'], 'ALERT', 'LOW'],
		'baseline, not enough'      => [['thold_type' => '1', 'bl_alert' => '2', 'bl_fail_count' => '1', 'bl_fail_trigger' => '2'], 'PENDING', 'HIGH'],
		'baseline, stale hi/lo'     => [['thold_type' => '1', 'acknowledgment' => 'on'], 'ACKNOWLEDGMENT_REQUIRED', null],
		'back to normal, unacked'   => [['thold_alert' => '0', 'acknowledgment' => 'on'], 'ACKNOWLEDGMENT_REQUIRED', null],
	]);

	it('shows a warning against the warning limits', function () : void {
		$threshold = mcp_threshold_problem(mcp_monitoring_threshold(['thold_fail_count' => '0', 'thold_warning_fail_count' => '2']));

		expect($threshold['highLimit'])->toBe('800')->and($threshold['lowLimit'])->toBeNull();
	});

	it('asks only for thresholds thold is checking now', function () : void {
		mcp_monitoring_run('cacti-get-problems');

		expect(mcp_monitoring_sql('thold_data'))->toContain(
			"WHERE h.status = 3 AND IFNULL(h.disabled, '') <> 'on' AND h.deleted = '' "
			. "AND td.thold_per_enabled = 'on' AND (td.thold_template_id = 0 OR td.template_enabled <> 'on' OR td.thold_enabled = 'on') "
			. "AND (td.acknowledgment = 'on' OR (CASE td.thold_type WHEN 1 THEN td.bl_alert ELSE td.thold_alert END) <> 0) "
			. 'ORDER BY td.lastchanged DESC, td.id ASC'
		);
	});

	it('gives null for a value that was never read', function () : void {
		expect(mcp_threshold_problem(mcp_monitoring_threshold(['lastread' => null]))['currentValue'])->toBeNull();
	});

	it('leaves out thresholds on graphs the user cannot see', function () : void {
		$GLOBALS['mcp_unit_thresholds'][] = mcp_monitoring_threshold(['id' => '10', 'local_graph_id' => '999', 'name_cache' => 'Secret']);
		$data = mcp_monitoring_run('cacti-get-problems');

		expect(array_column($data['thresholds'], 'name'))->toBe(['thresholds/9']);
	});

	it('looks past hidden thresholds for visible ones, but not without end', function () : void {
		$hidden = fn (int $count) => array_map(fn (int $id) => mcp_monitoring_threshold(['id' => (string) $id, 'local_graph_id' => '999']), range(1000, 999 + $count));

		$GLOBALS['mcp_unit_thresholds'] = [...$hidden(MCP_THRESHOLD_BATCH), mcp_monitoring_threshold()];
		$data = mcp_monitoring_run('cacti-get-problems');
		expect($data['thresholds'])->toHaveCount(1)->and($data['truncated'])->toBe([]);

		$GLOBALS['mcp_unit_thresholds'] = [...$hidden(MCP_THRESHOLD_BATCH * MCP_THRESHOLD_BATCHES), mcp_monitoring_threshold()];
		$data = mcp_monitoring_run('cacti-get-problems');
		expect($data['thresholds'])->toBe([])->and($data['truncated'])->toBe(['thresholds']);
	});

	it('cuts the list at the limit', function () : void {
		$GLOBALS['mcp_unit_thresholds'] = [mcp_monitoring_threshold(), mcp_monitoring_threshold(['id' => '10'])];
		$data = mcp_monitoring_run('cacti-get-problems', ['limit' => 1]);

		expect($data['thresholds'])->toHaveCount(1)->and($data['truncated'])->toBe(['thresholds']);
	});

	it('needs a thold realm', function () : void {
		$data = mcp_monitoring_run('cacti-get-problems', [], 11);

		expect($data['thresholds'])->toBe([])
			->and($data['notChecked'])->toContain(['check' => 'thresholds', 'reason' => 'PERMISSION_DENIED']);
	});

	it('fails when a threshold query fails', function () : void {
		$GLOBALS['mcp_unit_thresholds'] = false;
		expect(fn () => mcp_monitoring_run('cacti-get-problems'))->toThrow(RuntimeException::class, 'Threshold query failed');

		$GLOBALS['mcp_unit_thresholds'] = [mcp_monitoring_threshold()];
		$GLOBALS['mcp_unit_state']['callbacks']['get_allowed_graphs'] = static fn () => false;
		expect(fn () => mcp_monitoring_run('cacti-get-problems'))->toThrow(RuntimeException::class, 'Graph query failed');
	});
});

describe('monitoring insights', function () : void {
	beforeEach(function () : void {
		$device = [
			'id' => '1', 'status' => '3', 'disabled' => '', 'status_fail_date' => '2026-01-01 12:00:00',
			'status_rec_date' => '2026-01-01 13:00:00', 'current_errors' => '2', 'polling_time' => '2.1',
			'total_polls' => '30', 'failed_polls' => '3', 'availability' => '90', 'site_id' => '0', 'poller_id' => '1',
		];
		$GLOBALS['mcp_unit_state']['devices'][7] = [$device, ['id' => '2', 'disabled' => 'on'] + $device];
	});

	it('honors row and realm permissions and reports unavailable incident sources', function () : void {
		$timeline = mcp_monitoring_run('cacti-get-timeline', ['limit' => 1]);
		expect($timeline['events'][0]['state'])->toBe('UP')
			->and($timeline['truncated'])->toBeTrue()
			->and(array_column($timeline['notChecked'], 'source'))->toBe(['thold', 'servcheck'])
			->and(mcp_monitoring_run('cacti-diagnose-device', ['name' => 'devices/1'])['finding'])->toBe('POLL_ERRORS');
		expect(fn () => mcp_monitoring_run('cacti-diagnose-device', ['name' => 'devices/3']))->toThrow(AbilitiesError::class);
		expect(fn () => mcp_monitoring_run('cacti-get-changes'))->toThrow(AbilitiesError::class);
		expect(fn () => mcp_monitoring_run('cacti-get-top-interfaces', [], 11))->toThrow(AbilitiesError::class);
	});

	it('supports hosts and hourly statistics on both schema versions', function () : void {
		unset($GLOBALS['mcp_unit_state']['devices'][7][0]['current_errors']);
		expect(mcp_monitoring_run('cacti-diagnose-device', ['name' => 'devices/1'])['currentErrors'])->toBeNull();
		foreach ([false, true] as $cf) {
			$GLOBALS['mcp_unit_state']['callbacks']['db_column_exists'] = fn () => $cf;
			$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = function ($sql) use ($cf) {
				if (str_contains($sql, 'FROM data_source_stats_hourly')) {
					expect(str_contains($sql, 's.cf = 0'))->toBe($cf);
				}

				return [];
			};
			expect(mcp_monitoring_run('cacti-get-top-interfaces')['interfaces'])->toBe([]);
		}
	});

	it('returns a cursor even when a page has no gaps and keeps site and collector links separate', function () : void {
		$page = mcp_monitoring_run('cacti-find-monitoring-gaps', ['limit' => 1]);
		expect($page)->toBe(['gaps' => [], 'nextDeviceId' => 1])
			->and(mcp_monitoring_run('cacti-get-topology')['dependencies'][0])->toBe(['device' => 'devices/1', 'poller' => 'pollers/1', 'site' => null])
			->and(mcp_monitoring_run('cacti-find-monitoring-gaps')['gaps'][0]['device'])->toBe('devices/2');
	});

	it('flags slow collectors and suppresses a direction belonging to a hidden graph', function () : void {
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = static function (string $sql) : array {
			if (str_contains($sql, 'FROM plugin_hooks')) {
				return [];
			}
			if (str_contains($sql, 'FROM poller')) {
				return [['disabled' => '', 'age' => 500, 'status' => 2, 'last_status' => 1764115200, 'avg_time' => 400, 'max_time' => 500]];
			}
			$row = ['host_id' => 1, 'id' => 5, 'speed' => 8000, 'snmp_index' => '2'];

			return [
				$row + ['local_graph_id' => 102, 'rrd_name' => 'traffic_out', 'average' => 500],
				$row + ['local_graph_id' => 101, 'rrd_name' => 'traffic_in', 'average' => 100],
			];
		};
		$poller = mcp_monitoring_run('cacti-get-poller-health', ['name' => 'pollers/1']);
		$interface = mcp_monitoring_run('cacti-get-top-interfaces')['interfaces'][0];
		expect($poller['averageOverInterval'])->toBeTrue()
			->and($poller['state'])->toBe('HEARTBEAT')
			->and($interface['outBps'])->toBeNull()
			->and($interface['utilizationPercent'])->toEqual(10);
	});

	it('gates audit and maintenance by plugin realm and returns metadata only', function () : void {
		$state = &$GLOBALS['mcp_unit_state'];
		$state['enabled_plugins'] += ['audit' => true, 'maint' => true, 'servcheck' => true];
		$state['callbacks']['db_fetch_assoc_prepared'] = static fn (string $sql) => match (true) {
			str_contains($sql, 'FROM plugin_hooks') => [],
			str_contains($sql, 'FROM plugin_realms') => [['id' => 24, 'file' => 'maint.php, audit.php,servcheck_test.php']],
			str_contains($sql, 'FROM audit_log') => [['event_time' => 1764115200, 'user_id' => 1, 'action' => 'save', 'target_type' => 'host', 'target_id' => '1', 'operation_outcome' => 'ok', 'payload' => 'omit']],
			str_contains($sql, 'FROM plugin_servcheck_log') => [['test_id' => 6, 'last_check' => '2026-03-01 00:00:00', 'result' => 'failed']],
			default => [['id' => 4, 'name' => 'Patch', 'stime' => 1764115200, 'etime' => 1764115500, 'active' => 1, 'mtype' => 2, 'minterval' => 3600]],
		};
		expect(fn () => mcp_monitoring_run('cacti-list-maintenance'))->toThrow(AbilitiesError::class);
		$state['realms'][7][] = 124;
		expect(mcp_monitoring_run('cacti-get-changes')['changes'][0])->not->toHaveKey('payload')
			->and(mcp_monitoring_run('cacti-list-maintenance')['windows'][0]['repeatSeconds'])->toBe(3600)
			->and(mcp_monitoring_run('cacti-get-timeline')['events'][0]['resource'])->toBe('serviceChecks/6');
	});
});

it('checks the MCP realm, collector and audit when a REST client requests an insight', function () : void {
	require_once __DIR__ . '/../../lib/rest_insights.php';

	$state = &$GLOBALS['mcp_unit_state'];
	$state['settings']['auth_method'] = '1';
	$state['callbacks']['db_fetch_cell_prepared'] = fn ($sql) => str_contains($sql, 'FROM plugin_realms') ? 30 : false;
	$GLOBALS['config']['poller_id'] = 1;
	expect(mcp_rest_insights(7))->toBe([]);
	$state['realms'][7][] = 130;
	$tools = mcp_rest_insights(7);
	expect($tools)->toHaveKey('cacti-get-topology')->not->toHaveKey('cacti-get-clog');
	$reply = $tools['cacti-get-topology']['run'](new stdClass());
	expect($reply['result']['dependencies'])->toBe([]);
	$writes = array_values(array_filter($state['queries'], fn ($q) => ($q['fn'] ?? '') === 'db_execute_prepared'));
	expect($writes[0]['params'][1])->toBe(0)
		->and($writes[0]['params'][2])->toBe(7)
		->and($writes[1]['params'][0])->toBe('succeeded');
	expect($tools['cacti-get-topology']['run']((object) ['limit' => 101])['status'])->toBe(400);
	$GLOBALS['config']['poller_id'] = 2;
	expect(mcp_rest_insights(7))->toBe([]);
});
