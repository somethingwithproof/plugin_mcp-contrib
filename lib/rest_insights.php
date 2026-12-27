<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

require_once __DIR__ . '/providers.php';

/**
 * Expose only the built-in monitoring analyses to authenticated core REST
 * requests. The REST adapter checks key scopes and accounts for key usage.
 * Token zero distinguishes REST calls from calls made with personal tokens.
 *
 * @param int $user Authenticated Cacti user.
 * @return array<string,array<string,mixed>> Visible descriptors and handlers.
 */
function mcp_rest_insights(int $user) : array {
	global $config;

	if ((int) ($config['poller_id'] ?? 0) !== 1 || !api_plugin_is_enabled('mcp') || $user <= 0 || !mcp_has_realm($user) || mcp_guest_user_id(true) === $user) {
		return [];
	}

	$registry = new AbilitiesRegistry();
	$registry->registerCategory('system', 'System');
	$registry->setExposure(fn (string $id, string $namespace) => mcp_is_exposed($id, $namespace, mcp_exposure_map()));
	mcp_register_insights($registry);
	$principal = ['user_id' => $user, 'token_id' => 0, 'scopes' => ['abilities:read']];
	$audit = fn ($request, $id, $outcome) => mcp_audit($principal, $request, $id, $outcome);
	$tools = [];

	foreach ($registry->discover($principal) as $descriptor) {
		$id = $descriptor['id'];
		$tools[$id] = $descriptor + [
			'run' => static function (stdClass $args) use ($registry, $principal, $id, $audit) : array {
				try {
					return ['result' => $registry->execute($principal, $id, $args, $audit)['result']];
				} catch (AbilitiesError $error) {
					return ['status' => $error->httpStatus(), 'reason' => $error->reason];
				}
			},
		];
	}

	return $tools;
}
