<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

/**
 * Register read-only analyses. The REST adapter uses the same schemas and registry.
 *
 * @param AbilitiesRegistry $registry Target registry.
 * @return void
 */
function mcp_register_insights(AbilitiesRegistry $registry) : void {
	$text   = ['type' => 'string'];
	$time   = ['type' => ['string', 'null']];
	$number = ['type' => ['number', 'null']];
	$int    = ['type' => 'integer'];
	$flag   = ['type' => 'boolean'];
	$list   = fn (array $fields) => ['type' => 'array', 'maxItems' => 100, 'items' => mcp_object_schema($fields)];
	$limit  = ['limit' => $int + ['minimum' => 1, 'maximum' => 100, 'description' => 'Maximum rows, default 25.']];
	$page   = $limit + ['afterDeviceId' => $int + ['minimum' => 0, 'maximum' => 2147483647]];
	$ref    = fn (string $collection) => ['name' => ['type' => 'string', 'pattern' => '^' . $collection . '/[1-9][0-9]{0,9}$', 'maxLength' => 32]];
	$window = $ref('graphs') + ['hours' => $int + ['minimum' => 1, 'maximum' => MCP_GRAPH_HOURS_MAX],
		'endTime' => $text + ['maxLength' => 25, 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(Z|[+-][0-9]{2}:[0-9]{2})$']];
	$graph = ['graph' => $text, 'verticalLabel' => $text, 'startTime' => $time, 'endTime' => $time, 'truncated' => $flag, 'omittedSeriesCount' => $int];

	$add = function (string $id, string $label, string $description, array $input, array $output, callable $execute, ?callable $extra = null) use ($registry) : void {
		$schema = mcp_object_schema($input);
		$schema['required'] = array_values(array_intersect(['name', 'capacity'], array_keys($input)));
		$registry->register($id, [
			'label'         => $label,
			'description'   => $description,
			'category'      => 'system',
			'input_schema'  => $schema,
			'output_schema' => mcp_object_schema($output),
			'annotations'   => ['readOnly' => true, 'destructive' => false, 'idempotent' => true],
			'permission'    => fn (int $user) => is_realm_allowed(MCP_BUILTIN_REALMS[$id], $user) && (!$extra || $extra($user)),
			'execute'       => $execute,
		]);
	};

	$add('cacti-get-timeline', 'Incident timeline', 'Merge the latest device failure and recovery times with visible threshold and service results. Devices retain only their last pair of transitions. Check notChecked for missing sources.',
		$limit, ['events' => $list(['time' => $text, 'resource' => $text, 'state' => $text]), 'truncated' => $flag,
			'notChecked' => $list(['source' => $text, 'reason' => $text])], 'mcp_timeline');
	$add('cacti-diagnose-device', 'Diagnose a device', 'Inspect a device’s last recorded status, reachability and polling errors without starting a poll.',
		$ref('devices'), ['device' => $text, 'state' => $text, 'disabled' => $flag, 'availabilityPercent' => $number, 'polls' => $int,
			'failedPolls' => $int, 'currentErrors' => ['type' => ['integer', 'null']], 'lastFailure' => $time, 'lastRecovery' => $time, 'finding' => $text], 'mcp_diagnose');
	$add('cacti-get-poller-health', 'Poller health', 'Compare collection duration with the polling interval and show the slowest permitted devices.',
		$ref('pollers') + $limit, ['poller' => $text, 'state' => $text, 'lastStatus' => $time, 'averageSeconds' => $number, 'maxSeconds' => $number,
			'intervalSeconds' => $int, 'averageOverInterval' => ['type' => ['boolean', 'null']],
			'slowest' => $list(['device' => $text, 'pollingTime' => $number])], 'mcp_poller_health', fn (int $user) => is_realm_allowed(3, $user));
	$add('cacti-compare-graph-data', 'Compare graph data', 'Compare average values in adjacent equal windows, default 24 hours each. A missing value or zero baseline has no percent change.',
		$window, $graph + ['previousStartTime' => $time, 'previousEndTime' => $time, 'series' => $list(['label' => $text, 'average' => $number,
			'previousAverage' => $number, 'change' => $number, 'changePercent' => $number])], 'mcp_compare_graph');
	$add('cacti-forecast-capacity', 'Forecast capacity', 'Estimate hours from the latest sample to a positive limit in graph units using a linear trend of bucket means. Defaults to 24 hours. A projection is not a guarantee.',
		$window + ['capacity' => ['type' => 'number', 'minimum' => 0]], $graph + ['series' => $list(['label' => $text, 'latest' => $number,
			'latestTime' => $time, 'ratePerHour' => $number, 'hoursToCapacity' => $number, 'state' => $text])], 'mcp_forecast');
	$add('cacti-get-changes', 'Configuration history', 'Read recent audit operations and targets without request contents.',
		$limit, ['changes' => $list(['time' => $time, 'userId' => $int, 'action' => $text, 'targetType' => $text, 'targetId' => $text, 'outcome' => $text])],
		'mcp_changes', fn (int $user) => mcp_source_allowed($user, 'audit', ['audit.php', 'audit_manage.php']));
	$add('cacti-list-maintenance', 'Maintenance windows', 'List enabled active or upcoming schedules and recurrence intervals in seconds.',
		$limit, ['windows' => $list(['name' => $text, 'displayName' => $text, 'start' => $time, 'end' => $time, 'active' => $flag, 'repeatSeconds' => $int])],
		'mcp_windows', fn (int $user) => mcp_source_allowed($user, 'maint', ['maint.php']));
	$add('cacti-get-top-interfaces', 'Top interfaces', 'Rank visible interface data sources by the larger hourly average direction in bits per second. Requires data source statistics. Missing link speed gives null utilization.',
		$limit, ['interfaces' => $list(['device' => $text, 'dataSource' => $text, 'index' => $text, 'inBps' => $number, 'outBps' => $number,
			'speedBps' => $number, 'utilizationPercent' => $number]), 'truncated' => $flag], 'mcp_interfaces', fn (int $user) => is_realm_allowed(7, $user));
	$next = ['nextDeviceId' => ['type' => ['integer', 'null']]];
	$add('cacti-find-monitoring-gaps', 'Monitoring coverage', 'Check a page of devices for disabled polling, no polls or no visible graph. Pass nextDeviceId as afterDeviceId even on empty pages.',
		$page, $next + ['gaps' => $list(['device' => $text, 'disabled' => $flag, 'neverPolled' => $flag, 'noVisibleGraph' => $flag])],
		fn (int $user, stdClass $args) => mcp_device_links($user, $args, true), fn (int $user) => is_realm_allowed(7, $user));
	$add('cacti-get-topology', 'Monitoring topology', 'Discover device dependencies on pollers and sites. These are configured relationships, not physical links. Pass nextDeviceId as afterDeviceId.',
		$page, $next + ['dependencies' => $list(['device' => $text, 'poller' => $time, 'site' => $time])],
		fn (int $user, stdClass $args) => mcp_device_links($user, $args, false));
}

/**
 * Read bounded rows and distinguish a query failure from an empty result.
 *
 * @param string $sql Query with a fixed projection.
 * @param array<int,mixed> $params Bound values.
 * @return list<array<string,mixed>> Rows.
 */
function mcp_insight_rows(string $sql, array $params = []) : array {
	$rows = db_fetch_assoc_prepared($sql, $params);
	if ($rows === false) {
		throw new RuntimeException('Monitoring query failed');
	}

	return array_values($rows);
}

/**
 * Check the registered plugin page realm, including multi-page realms.
 *
 * @param int $user Cacti user.
 * @param string $plugin Plugin directory.
 * @param list<string> $pages Permitted pages.
 * @return bool Whether a page is permitted.
 */
function mcp_source_allowed(int $user, string $plugin, array $pages) : bool {
	if (!api_plugin_is_enabled($plugin)) {
		return false;
	}

	foreach (mcp_insight_rows('SELECT id, file FROM plugin_realms WHERE plugin = ?', [$plugin]) as $realm) {
		if (array_intersect($pages, array_map('trim', explode(',', $realm['file']))) && is_realm_allowed(100 + (int) $realm['id'], $user)) {
			return true;
		}
	}

	return false;
}

/**
 * Return a bounded page through core device permissions.
 *
 * @param int $user Cacti user.
 * @param int $limit Row limit.
 * @param string $where Core device predicate.
 * @param string $order Outer host sort.
 * @return array<int,array<string,mixed>> Devices.
 */
function mcp_insight_devices(int $user, int $limit, string $where = '', string $order = 'h1.id') : array {
	$total = -1;
	$rows = get_allowed_devices($where, $order, '0,' . $limit, $total, $user);
	if ($rows === false) {
		throw new RuntimeException('Device query failed');
	}

	return $rows;
}

/**
 * Merge transitions and optional event logs in UTC.
 *
 * @param int $user Cacti user.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Events and unavailable sources.
 */
function mcp_timeline(int $user, stdClass $args) : array {
	$limit = $args->limit ?? 25;
	$events = $missing = [];
	$rows = mcp_insight_devices($user, $limit + 1, '', 'GREATEST(h1.status_fail_date, h1.status_rec_date) DESC, h1.id');

	foreach ($rows as $row) {
		foreach (['status_fail_date' => 'DOWN', 'status_rec_date' => 'UP'] as $key => $state) {
			$time = mcp_time($row[$key]);
			if ($time !== null) {
				$events[] = ['time' => $time, 'resource' => 'devices/' . (int) $row['id'], 'state' => $state];
			}
		}
	}

	$partial = false;
	foreach (['thold', 'servcheck'] as $source) {
		if (!api_plugin_is_enabled($source)) {
			$missing[] = ['source' => $source, 'reason' => 'NOT_INSTALLED'];
		} elseif ($source === 'thold' && is_realm_allowed(7, $user) && mcp_thold_allowed($user)) {
			$logs = mcp_insight_rows('SELECT time, local_graph_id, threshold_id, status FROM plugin_thold_log ORDER BY time DESC, id DESC LIMIT 201');
			$partial = count($logs) > 200;
			$visible = mcp_visible_graph_ids($user, array_column($logs, 'local_graph_id'));
			foreach ($logs as $log) {
				$time = mcp_time($log['time']);
				if ($time !== null && isset($visible[(int) $log['local_graph_id']])) {
					$events[] = ['time' => $time, 'resource' => 'thresholds/' . (int) $log['threshold_id'], 'state' => 'THOLD_' . (int) $log['status']];
				}
			}
		} elseif ($source === 'servcheck' && mcp_source_allowed($user, 'servcheck', ['servcheck_test.php'])) {
			foreach (mcp_insight_rows('SELECT last_check, test_id, result FROM plugin_servcheck_log ORDER BY last_check DESC, id DESC LIMIT ' . (int) ($limit + 1)) as $log) {
				$time = mcp_time($log['last_check']);
				if ($time !== null) {
					$events[] = ['time' => $time, 'resource' => 'serviceChecks/' . (int) $log['test_id'], 'state' => (string) $log['result']];
				}
			}
		} else {
			$missing[] = ['source' => $source, 'reason' => 'PERMISSION_DENIED'];
		}
	}

	usort($events, fn ($a, $b) => strcmp($b['time'], $a['time']));

	return ['events' => array_slice($events, 0, $limit), 'notChecked' => $missing, 'truncated' => $partial || count($events) > $limit];
}

/**
 * Diagnose without probing the device or exposing the raw poller error.
 *
 * @param int $user Cacti user.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Device health.
 */
function mcp_diagnose(int $user, stdClass $args) : array {
	$id = (int) substr($args->name, 8);
	$total = -1;
	$rows = get_allowed_devices('', '', '1', $total, $user, $id);
	if ($rows === false) {
		throw new RuntimeException('Device query failed');
	}
	if (!$rows) {
		throw new AbilitiesError('NOT_FOUND', 'DEVICE_NOT_FOUND');
	}

	$row = reset($rows);
	$state = MCP_DEVICE_STATES[(int) $row['status']] ?? 'UNKNOWN';
	$disabled = $row['disabled'] === 'on';
	$polls = (int) $row['total_polls'];
	$errors = isset($row['current_errors']) ? (int) $row['current_errors'] : null;

	return [
		'device' => $args->name, 'disabled' => $disabled, 'state' => $state, 'polls' => $polls,
		'failedPolls' => (int) $row['failed_polls'], 'currentErrors' => $errors,
		'availabilityPercent' => $polls ? (float) $row['availability'] : null,
		'lastFailure' => mcp_time($row['status_fail_date']), 'lastRecovery' => mcp_time($row['status_rec_date']),
		'finding' => match (true) {
			$disabled => 'DISABLED',
			!$polls => 'NEVER_POLLED',
			$state !== 'UP' => $state,
			$errors > 0 => 'POLL_ERRORS',
			default => 'OK',
		},
	];
}

/**
 * Report interval pressure and the slowest devices the caller may see.
 *
 * @param int $user Cacti user.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Collector health.
 */
function mcp_poller_health(int $user, stdClass $args) : array {
	$id = (int) substr($args->name, 8);
	$rows = mcp_insight_rows('SELECT status, disabled, avg_time, max_time, last_status,
		UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS age FROM poller WHERE id = ?', [$id]);
	if (!$rows) {
		throw new AbilitiesError('NOT_FOUND', 'POLLER_NOT_FOUND');
	}
	$row = $rows[0];
	$interval = (int) read_config_option('poller_interval');
	$average = $row['avg_time'] === null ? null : (float) $row['avg_time'];
	$devices = mcp_insight_devices($user, $args->limit ?? 25, "h.poller_id = $id AND h.disabled <> 'on'", 'h1.polling_time DESC, h1.id');
	$state = match (true) {
		$row['disabled'] === 'on' => 'DISABLED',
		(int) $row['status'] !== 0 && (int) $row['age'] > MCP_POLLER_SILENT_SECONDS => 'HEARTBEAT',
		default => MCP_POLLER_STATES[(int) $row['status']] ?? 'UNKNOWN',
	};

	return [
		'poller' => $args->name, 'state' => $state, 'lastStatus' => mcp_time($row['last_status']),
		'averageSeconds' => $average, 'maxSeconds' => $row['max_time'] === null ? null : (float) $row['max_time'],
		'intervalSeconds' => $interval, 'averageOverInterval' => $average === null || $interval <= 0 ? null : $average > $interval,
		'slowest' => array_map(fn ($device) => ['device' => 'devices/' . (int) $device['id'], 'pollingTime' => (float) $device['polling_time']], array_values($devices)),
	];
}

/**
 * Inventory links and gaps use the same stable device cursor.
 *
 * @param int $user Cacti user.
 * @param stdClass $args Validated arguments.
 * @param bool $coverage Report coverage instead of dependencies.
 * @return array<string,mixed> One device page.
 */
function mcp_device_links(int $user, stdClass $args, bool $coverage) : array {
	$limit = $args->limit ?? 25;
	$rows = mcp_insight_devices($user, $limit + 1, 'h.id > ' . (int) ($args->afterDeviceId ?? 0));
	$items = [];
	$next = null;
	foreach (array_slice($rows, 0, $limit) as $row) {
		$id = (int) $row['id'];
		$next = $id;
		$item = ['device' => 'devices/' . $id];
		if (!$coverage) {
			$items[] = $item + ['poller' => mcp_reference($row, 'poller_id', 'pollers'), 'site' => mcp_reference($row, 'site_id', 'sites')];
			continue;
		}
		$total = -1;
		$graphs = get_allowed_graphs("gl.host_id = $id", '', '0,1', $total, $user);
		if ($graphs === false) {
			throw new RuntimeException('Graph query failed');
		}
		$flags = ['disabled' => $row['disabled'] === 'on', 'neverPolled' => !(int) $row['total_polls'], 'noVisibleGraph' => !$graphs];
		if (in_array(true, $flags, true)) {
			$items[] = $item + $flags;
		}
	}

	return [($coverage ? 'gaps' : 'dependencies') => $items, 'nextDeviceId' => count($rows) > $limit ? $next : null];
}

/**
 * Read audit metadata only. Never return request or change payloads.
 *
 * @param int $user Cacti user checked by the registry.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Recent changes.
 */
function mcp_changes(int $user, stdClass $args) : array {
	$rows = mcp_insight_rows("SELECT event_time, user_id, action, target_type, target_id, operation_outcome
		FROM audit_log WHERE target_type <> '' AND action <> '' ORDER BY event_time DESC, id DESC LIMIT " . (int) ($args->limit ?? 25));

	return ['changes' => array_map(fn ($row) => [
		'time' => mcp_time($row['event_time']), 'userId' => (int) $row['user_id'], 'action' => (string) $row['action'],
		'targetType' => (string) $row['target_type'], 'targetId' => (string) $row['target_id'], 'outcome' => (string) $row['operation_outcome'],
	], $rows)];
}

/**
 * Read scheduled maintenance from the maint plugin.
 *
 * @param int $user Cacti user checked by the registry.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Active and planned windows.
 */
function mcp_windows(int $user, stdClass $args) : array {
	$rows = mcp_insight_rows("SELECT id, name, stime, etime, mtype, minterval, stime <= UNIX_TIMESTAMP() AS active
		FROM plugin_maint_schedules WHERE enabled = 'on' AND etime >= UNIX_TIMESTAMP() ORDER BY stime, id LIMIT " . (int) ($args->limit ?? 25));

	return ['windows' => array_map(fn ($row) => [
		'name' => 'maintenanceWindows/' . (int) $row['id'], 'displayName' => (string) $row['name'],
		'start' => mcp_time($row['stime']), 'end' => mcp_time($row['etime']), 'active' => (bool) $row['active'],
		'repeatSeconds' => (int) $row['mtype'] === 2 ? (int) $row['minterval'] : 0,
	], $rows)];
}

/**
 * Limit candidate work before checking device and graph permissions. Each graph
 * must draw the direction whose statistics it grants access to.
 *
 * @param int $user Cacti user.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Ranked traffic and utilization.
 */
function mcp_interfaces(int $user, stdClass $args) : array {
	$limit = $args->limit ?? 25;
	// Cacti 1.2 stores only the average consolidation function.
	$average = db_column_exists('data_source_stats_hourly', 'cf') ? 's.cf = 0 AND ' : '';
	$rows = mcp_insight_rows("SELECT DISTINCT dl.id, dl.host_id, dl.snmp_index, gi.local_graph_id, s.rrd_name, s.average,
		COALESCE(NULLIF(hs.field_value + 0, 0) * 1000000, ls.field_value + 0) AS speed
		FROM data_source_stats_hourly AS s
		INNER JOIN data_local AS dl ON dl.id = s.local_data_id
		INNER JOIN data_template_rrd AS r ON r.local_data_id = dl.id AND r.data_source_name = s.rrd_name
		INNER JOIN graph_templates_item AS gi ON gi.task_item_id = r.id
		LEFT JOIN host_snmp_cache AS hs ON hs.host_id = dl.host_id AND hs.snmp_query_id = dl.snmp_query_id
			AND hs.snmp_index = dl.snmp_index AND hs.field_name = 'ifHighSpeed'
		LEFT JOIN host_snmp_cache AS ls ON ls.host_id = dl.host_id AND ls.snmp_query_id = dl.snmp_query_id
			AND ls.snmp_index = dl.snmp_index AND ls.field_name = 'ifSpeed'
		WHERE {$average}s.rrd_name IN ('traffic_in','traffic_out') AND s.average >= 0 AND dl.snmp_index <> ''
			AND gi.local_graph_id > 0 AND gi.graph_type_id IN (4,5,6,7,8,20)
		ORDER BY s.average DESC, dl.id, gi.local_graph_id, s.rrd_name LIMIT 1001");
	$partial = count($rows) > 1000;
	$rows = array_slice($rows, 0, 1000);
	$graphs = mcp_visible_graph_ids($user, array_column($rows, 'local_graph_id'));
	$ids = array_unique(array_map('intval', array_column($rows, 'host_id')));
	$devices = $ids ? array_flip(array_column(mcp_insight_devices($user, count($ids), 'h.id IN (' . implode(',', $ids) . ')'), 'id')) : [];
	$items = [];

	foreach ($rows as $row) {
		if (!isset($graphs[$row['local_graph_id']], $devices[$row['host_id']])) {
			continue;
		}
		$id = (int) $row['id'];
		$speed = (float) $row['speed'];
		$bps = (float) $row['average'] * 8;
		$items[$id] ??= [
			'device' => 'devices/' . (int) $row['host_id'], 'dataSource' => 'dataSources/' . $id, 'index' => (string) $row['snmp_index'],
			'inBps' => null, 'outBps' => null, 'speedBps' => $speed > 0 ? $speed : null,
			'utilizationPercent' => $speed > 0 ? 100 * $bps / $speed : null,
		];
		$items[$id][$row['rrd_name'] === 'traffic_in' ? 'inBps' : 'outBps'] = $bps;
	}

	return ['interfaces' => array_slice(array_values($items), 0, $limit), 'truncated' => $partial || count($items) > $limit];
}

/**
 * Compare the same exported series, rejecting a changed legend or unit.
 *
 * @param int $user Cacti user.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Adjacent window averages.
 */
function mcp_compare_graph(int $user, stdClass $args) : array {
	$end = mcp_graph_end_time($args->endTime ?? null);
	$hours = $args->hours ?? MCP_GRAPH_HOURS_DEFAULT;
	if ($end <= 2 * $hours * 3600) {
		throw new AbilitiesError('INVALID_ARGUMENT', 'INVALID_ARGUMENTS');
	}

	$read = fn (int $at) => mcp_graph_data($user, (object) [
		'name' => $args->name, 'hours' => $hours, 'points' => 0, 'endTime' => gmdate('Y-m-d\TH:i:s\Z', $at),
	]);
	$data = $read($end);
	$previous = $read($end - $hours * 3600);
	if ($data['verticalLabel'] !== $previous['verticalLabel'] || array_column($data['series'], 'label') !== array_column($previous['series'], 'label')) {
		throw new AbilitiesError('FAILED_PRECONDITION', 'GRAPH_DATA_UNAVAILABLE');
	}
	$series = [];
	foreach ($data['series'] as $i => $row) {
		$now = $row['average'];
		$then = $previous['series'][$i]['average'];
		$change = $now === null || $then === null ? null : $now - $then;
		$series[] = ['label' => $row['label'], 'average' => $now, 'previousAverage' => $then, 'change' => $change,
			'changePercent' => $change === null || $then == 0 ? null : 100 * $change / abs($then)];
	}

	unset($data['title'], $data['device'], $data['stepSeconds']);
	$data['series'] = $series;
	$data['previousStartTime'] = $previous['startTime'];
	$data['previousEndTime'] = $previous['endTime'];

	return $data;
}

/**
 * Fit bucket averages against elapsed hours, preserving the time of gaps.
 *
 * @param list<array{time:?string,average:?float}> $points Graph trend.
 * @return ?float Change per hour, or null for insufficient observations.
 */
function mcp_hourly_slope(array $points) : ?float {
	$x = $y = [];
	foreach ($points as $point) {
		if ($point['time'] !== null && $point['average'] !== null) {
			$x[] = strtotime($point['time']) / 3600;
			$y[] = $point['average'];
		}
	}
	if (count($x) < 3) {
		return null;
	}
	$mx = mcp_average($x);
	$my = mcp_average($y);
	$variance = $covariance = 0.0;
	foreach ($x as $i => $hour) {
		$variance += ($hour - $mx) ** 2;
		$covariance += ($hour - $mx) * ($y[$i] - $my);
	}

	return $variance > 0 ? $covariance / $variance : null;
}

/**
 * Estimate time to a user-specified capacity in the graph's own units.
 *
 * @param int $user Cacti user.
 * @param stdClass $args Validated arguments.
 * @return array<string,mixed> Per-series projections.
 */
function mcp_forecast(int $user, stdClass $args) : array {
	if ($args->capacity <= 0 || !is_finite($args->capacity)) {
		throw new AbilitiesError('INVALID_ARGUMENT', 'INVALID_ARGUMENTS');
	}
	$data = mcp_graph_data($user, $args);
	unset($data['title'], $data['device'], $data['stepSeconds']);
	foreach ($data['series'] as $i => $row) {
		$rate = mcp_hourly_slope($row['points']);
		$latest = $row['latest'];
		$state = match (true) {
			$latest === null => 'INSUFFICIENT_DATA',
			$latest >= $args->capacity => 'REACHED',
			$rate === null => 'INSUFFICIENT_DATA',
			$rate <= 0 => 'NOT_GROWING',
			default => 'PROJECTED',
		};
		$hours = match ($state) {
			'REACHED' => 0,
			'PROJECTED' => ($args->capacity - $latest) / $rate,
			default => null,
		};
		$data['series'][$i] = [
			'label' => $row['label'], 'latest' => $latest, 'latestTime' => $row['latestTime'], 'ratePerHour' => $rate,
			'hoursToCapacity' => $hours, 'state' => $state,
		];
	}

	return $data;
}
