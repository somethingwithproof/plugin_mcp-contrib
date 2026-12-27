<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

declare(strict_types=1);

if (!function_exists('mcp_unit_register_hyphenated_ability')) {
	/**
	 * Register a sample hyphenated ability for namespace extraction tests.
	 *
	 * @param AbilitiesRegistrar $registrar Abilities registrar instance.
	 * @return void
	 */
	function mcp_unit_register_hyphenated_ability(AbilitiesRegistrar $registrar) : void {
		$registrar->register('site-tools-list-items', [
			'label'         => 'List site items',
			'description'   => '',
			'category'      => 'inventory',
			'input_schema'  => mcp_object_schema([]),
			'output_schema' => mcp_object_schema([]),
			'annotations'   => ['readOnly' => true, 'destructive' => false, 'idempotent' => true],
			'permission'    => static fn (int $user) => $user === 1,
			'execute'       => static fn () => [],
		]);
	}
}

describe('Integrations', function () {
	beforeEach(function () : void {
		date_default_timezone_set('UTC');
		mcp_unit_reset_state();
		$GLOBALS['config'] = ['cacti_version' => '1.2.31', 'base_path' => '/tmp'];
	});

	it('registers all four decoupled integration hooks on install', function () : void {
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = fn (string $sql, array $params) => 9;

		plugin_mcp_install();
		$hooks = $GLOBALS['mcp_unit_state']['hooks'];

		expect($hooks)->toContain(['mcp', 'casc_register_providers', 'mcp_casc_register_providers', 'setup.php'])
			->and($hooks)->toContain(['mcp', 'doctor_register_checks', 'mcp_doctor_register_checks', 'setup.php'])
			->and($hooks)->toContain(['mcp', 'doctor_register_debug_info', 'mcp_doctor_register_debug_info', 'setup.php'])
			->and($hooks)->toContain(['mcp', 'api_register_resources', 'mcp_api_register_resources', 'setup.php']);
	});

	it('separates config from runtime state in static schema YAML', function () : void {
		$path = dirname(__DIR__, 2) . '/schema/mcp.schema.yaml';
		expect($path)->toBeFile();
		$content = (string) file_get_contents($path);

		expect($content)->toContain('SPDX-License-Identifier: GPL-2.0-or-later')
			->and($content)->toContain('config:')
			->and($content)->toContain('mcp_public_url:')
			->and($content)->toContain('state:')
			->and($content)->toContain('reconciledByCasc: false')
			->and($content)->toContain('plugin_mcp_token:')
			->and($content)->toContain('plugin_mcp_audit:')
			->and($content)->toContain('plugin_mcp_ability:')
			->and($content)->not->toContain('ability_enablement_policy:');
	});

	it('migrates missing hooks idempotently on upgrade and preserves enabled status', function () : void {
		// Existing enabled installation with only the original 3 hooks registered.
		$existingHooks = [
			'config_settings:mcp_config_settings'           => 1,
			'config_arrays:mcp_config_arrays'               => 1,
			'draw_navigation_text:mcp_draw_navigation_text' => 0,
		];
		$pluginStatus = 1;

		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = function (string $sql, array $params) use (&$existingHooks, &$pluginStatus) {
			if (str_contains($sql, 'FROM plugin_config')) {
				return $pluginStatus;
			}

			if (str_contains($sql, 'FROM plugin_hooks')) {
				expect($sql)->toContain('`function` = ?');
				$key = $params[1] . ':' . $params[2];

				return array_key_exists($key, $existingHooks) ? 1 : false;
			}

			return false;
		};
		$GLOBALS['mcp_unit_state']['callbacks']['api_plugin_register_hook'] = function (string $plugin, string $hook, string $function, string $file, bool $enable) use (&$existingHooks) : void {
			$existingHooks[$hook . ':' . $function] = $enable ? 1 : 0;
		};

		expect(plugin_mcp_upgrade())->toBeTrue()
			->and($GLOBALS['mcp_unit_state']['hooks_enabled'])->toHaveCount(4);

		foreach ($GLOBALS['mcp_unit_state']['hooks_enabled'] as $entry) {
			expect($entry[4])->toBeTrue('New hooks on enabled plugin must be registered enabled');
		}
		// Existing hook's disabled status was preserved untouched.
		expect($existingHooks['draw_navigation_text:mcp_draw_navigation_text'])->toBe(0);

		// Second call is an idempotent no-op.
		$GLOBALS['mcp_unit_state']['hooks_enabled'] = [];
		expect(plugin_mcp_upgrade())->toBeFalse()
			->and($GLOBALS['mcp_unit_state']['hooks_enabled'])->toBe([]);

		// Disabled plugin registers missing hooks disabled.
		$existingHooks = ['config_settings:mcp_config_settings' => 0];
		$pluginStatus  = 0;
		expect(plugin_mcp_upgrade())->toBeTrue()
			->and($GLOBALS['mcp_unit_state']['hooks_enabled'])->toHaveCount(6);

		foreach ($GLOBALS['mcp_unit_state']['hooks_enabled'] as $entry) {
			expect($entry[4])->toBeFalse('New hooks on disabled plugin must be registered disabled');
		}
	});

	it('registers CasC provider descriptor and supports export, validate, plan, and apply', function () : void {
		$recorded  = [];
		$registrar = new class($recorded) {
			/** @param array<int, array<string, mixed>> $recorded */
			public function __construct(public array &$recorded) {
			}

			/** @param array<string, mixed> $descriptor */
			public function register(array $descriptor) : void {
				$this->recorded[] = $descriptor;
			}
		};

		$descriptor = mcp_casc_register_providers($registrar);
		expect($descriptor['slug'])->toBe('mcp')
			->and($descriptor['schemaVersion'])->toBe('1.0')
			->and($descriptor['export'])->toBe('mcp_casc_export')
			->and($descriptor['validate'])->toBe('mcp_casc_validate')
			->and($descriptor['plan'])->toBe('mcp_casc_plan')
			->and($descriptor['apply'])->toBe('mcp_casc_apply')
			->and($descriptor['describeSchema'])->toBe('mcp_casc_describe_schema')
			->and($descriptor['schema'])->toBeArray()
			->and($recorded)->toHaveCount(1)
			->and($descriptor['schema']['state']['reconciled'])->toBeFalse();

		// Export returns config only and never tokens or hashes.
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'HTTPS://Cacti.Example.com/cacti/';
		$exported = mcp_casc_export();
		expect($exported)->toBe([
			'schemaVersion' => '1.0',
			'config'        => ['mcp_public_url' => 'https://cacti.example.com/cacti'],
		])
			->and(strtolower((string) json_encode($exported)))->not->toContain('token');

		// Validate accepts valid HTTPS and loopback HTTP, rejects plain HTTP, state/tokens, unknown keys, and >255 chars.
		expect(mcp_casc_validate(['schemaVersion' => '1.0', 'config' => ['mcp_public_url' => 'https://cacti.example.com/cacti']]))->toBe([])
			->and(mcp_casc_validate(['config' => ['mcp_public_url' => 'http://localhost:8080/cacti']]))->toBe([])
			->and(mcp_casc_validate(['config' => ['mcp_public_url' => '']]))->toBe([])
			->and(mcp_casc_validate(['config' => ['mcp_public_url' => 'http://cacti.example.com']]))->not->toBe([])
			->and(mcp_casc_validate(['config' => ['mcp_public_url' => 'https://example.com/' . str_repeat('a', 250)]]))->not->toBe([])
			->and(mcp_casc_validate(['config' => ['mcp_public_url' => 123]]))->not->toBe([])
			->and(mcp_casc_validate(['config' => ['unknown_key' => 'x']]))->not->toBe([])
			->and(mcp_casc_validate(['schemaVersion' => '2.0', 'config' => []]))->not->toBe([])
			->and(mcp_casc_validate(['config' => 'not-an-array']))->not->toBe([])
			->and(mcp_casc_validate(['state' => ['plugin_mcp_token' => []], 'config' => []]))->not->toBe([])
			->and(mcp_casc_validate(['tokens' => ['cmcp_pat_' . str_repeat('a', 64)]]))->not->toBe([]);

		// Plan detects drift and dryRun does not write.
		$plan = mcp_casc_plan(['config' => ['mcp_public_url' => 'https://new.example.com/cacti/']]);
		expect($plan)->toHaveCount(1)
			->and($plan[0]['operation'])->toBe('update')
			->and($plan[0]['key'])->toBe('mcp_public_url')
			->and($plan[0]['before'])->toBe('https://cacti.example.com/cacti')
			->and($plan[0]['after'])->toBe('https://new.example.com/cacti');

		$dry = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://new.example.com/cacti/']], '', ['dryRun' => true]);
		expect($dry['ok'])->toBeTrue()
			->and($dry['applied'])->toBeFalse()
			->and($dry['dryRun'])->toBeTrue()
			->and($GLOBALS['mcp_unit_state']['settings']['mcp_public_url'])->toBe('HTTPS://Cacti.Example.com/cacti/');

		// Apply persists normalized URL.
		$applied = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://new.example.com/cacti/']], 'planhash', []);
		expect($applied['ok'])->toBeTrue()
			->and($applied['applied'])->toBeTrue()
			->and($GLOBALS['mcp_unit_state']['settings']['mcp_public_url'])->toBe('https://new.example.com/cacti');

		// Re-applying same config is a clean no-op.
		$noop = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://new.example.com/cacti']]);
		expect($noop['ok'])->toBeTrue()
			->and($noop['applied'])->toBeTrue()
			->and($noop['changes'])->toBe([]);

		// Invalid desired config fails plan and apply cleanly.
		$badPlan  = mcp_casc_plan(['config' => ['mcp_public_url' => 'http://insecure.example']]);
		$badApply = mcp_casc_apply(['config' => ['mcp_public_url' => 'http://insecure.example']]);
		expect($badPlan)->toHaveCount(1)
			->and($badPlan[0]['operation'])->toBe('error')
			->and($badApply['ok'])->toBeFalse()
			->and($badApply['applied'])->toBeFalse()
			->and($badApply['errors'])->not->toBeEmpty();

		// Persisted invalid URL (normalized export is "") is still detected and cleared when desired is "".
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'http://cacti.example.com';
		$clearPlan = mcp_casc_plan(['config' => ['mcp_public_url' => '']]);
		expect($clearPlan)->toHaveCount(1)
			->and($clearPlan[0]['before'])->toBe('http://cacti.example.com')
			->and($clearPlan[0]['after'])->toBe('');

		$cleared = mcp_casc_apply(['config' => ['mcp_public_url' => '']]);
		expect($cleared['ok'])->toBeTrue()
			->and($cleared['applied'])->toBeTrue()
			->and($GLOBALS['mcp_unit_state']['settings']['mcp_public_url'])->toBe('');

		// Already empty setting remains a clean no-op when desired is "".
		$emptyNoop = mcp_casc_plan(['config' => ['mcp_public_url' => '']]);
		expect($emptyNoop)->toBe([]);

		// Silent persistence failure in void set_config_option() is caught by readback verification.
		$GLOBALS['mcp_unit_state']['callbacks']['set_config_option'] = function (string $name, mixed $value) : void {
			// Simulate SQL failure where set_config_option() returns void without persisting.
		};
		$failedPersist = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://failed.example.com/cacti']]);
		expect($failedPersist['ok'])->toBeFalse()
			->and($failedPersist['applied'])->toBeFalse()
			->and($failedPersist['errors'])->toBe(['Failed to persist mcp_public_url setting.']);
		unset($GLOBALS['mcp_unit_state']['callbacks']['set_config_option']);
	});

	it('supports Doctor checks in list and run modes with zero secret leakage', function () : void {
		$expectedKeys = ['id', 'plugin', 'category', 'title', 'status', 'message', 'details', 'remediation'];

		// mode=list returns info status for all checks.
		$listed = mcp_doctor_register_checks(['mode' => 'list']);
		expect($listed)->toHaveCount(3);

		foreach ($listed as $check) {
			expect(array_keys($check))->toBe($expectedKeys)
				->and($check['plugin'])->toBe('mcp')
				->and($check['id'])->toStartWith('mcp.')
				->and($check['status'])->toBe('info');
		}

		// mode=run healthy state.
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'https://cacti.example.com/cacti';
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token'   => true,
			'plugin_mcp_audit'   => true,
			'plugin_mcp_ability' => true,
		];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_row_prepared'] = fn (string $sql, array $params) => [
			'total_count'             => '3',
			'active_count'            => '2',
			'expired_unrevoked_count' => '0',
			'revoked_count'           => '1',
		];

		$okChecks = mcp_doctor_register_checks(['mode' => 'run']);
		$byId     = array_column($okChecks, null, 'id');
		expect($byId['mcp.public_url']['status'])->toBe('ok')
			->and($byId['mcp.schema_tables']['status'])->toBe('ok')
			->and($byId['mcp.tokens_health']['status'])->toBe('ok');

		// Ensure no secret hashes or tokens appear anywhere in doctor check output.
		$encoded = (string) json_encode($okChecks);
		expect($encoded)->not->toContain('cmcp_pat_')
			->and($encoded)->not->toContain('token_hash');

		// mode=run warning states (unset URL + expired unrevoked tokens).
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = '';
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_row_prepared'] = fn (string $sql, array $params) => [
			'total_count'             => '4',
			'active_count'            => '1',
			'expired_unrevoked_count' => '2',
			'revoked_count'           => '1',
		];
		$warnById = array_column(mcp_doctor_register_checks(['mode' => 'run']), null, 'id');
		expect($warnById['mcp.public_url']['status'])->toBe('warn')
			->and($warnById['mcp.tokens_health']['status'])->toBe('warn');

		// mode=run failure states (invalid non-HTTPS URL, missing tables, failed token query).
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'http://public.example.com';
		$GLOBALS['mcp_unit_state']['tables'] = ['plugin_mcp_audit' => true];
		$failById = array_column(mcp_doctor_register_checks(['mode' => 'run']), null, 'id');
		expect($failById['mcp.public_url']['status'])->toBe('fail')
			->and($failById['mcp.schema_tables']['status'])->toBe('fail')
			->and($failById['mcp.tokens_health']['status'])->toBe('fail');

		// Table present but query fails -> fail.
		$GLOBALS['mcp_unit_state']['tables']['plugin_mcp_token'] = true;
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_row_prepared'] = fn (string $sql, array $params) => false;
		$queryFailById = array_column(mcp_doctor_register_checks(['mode' => 'run']), null, 'id');
		expect($queryFailById['mcp.tokens_health']['status'])->toBe('fail');
	});

	it('returns Doctor debug info site health section without secrets', function () : void {
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'https://cacti.example.com/cacti';
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token'   => true,
			'plugin_mcp_audit'   => true,
			'plugin_mcp_ability' => true,
		];

		$sections = mcp_doctor_register_debug_info();
		expect($sections)->toHaveCount(1);

		$section = $sections[0];
		expect($section['id'])->toBe('mcp.runtime')
			->and($section['plugin'])->toBe('mcp')
			->and($section['label'])->toBe('MCP Runtime')
			->and($section['private'])->toBeFalse();

		$fields = $section['fields'];
		expect(array_keys($fields))->toBe(
			['version', 'php_version', 'public_url_configured', 'schema_tables_present', 'registered_abilities_count']
		)
			->and($fields['version']['value'])->toBe(plugin_mcp_version()['version'])
			->and($fields['php_version']['value'])->toBe(PHP_VERSION)
			->and($fields['public_url_configured']['value'])->toBeTrue()
			->and($fields['schema_tables_present']['value'])->toBeTrue()
			->and($fields['registered_abilities_count']['value'])->toBe(count(MCP_BUILTIN_REALMS));

		$encoded = (string) json_encode($sections);
		expect($encoded)->not->toContain('cmcp_pat_')
			->and($encoded)->not->toContain('token_hash');
	});

	it('appends MCP resource descriptors referencing schema on api_register_resources', function () : void {
		$existing = [['plugin' => 'other', 'collection' => 'otherItems']];
		$result   = mcp_api_register_resources($existing);

		expect($result)->toHaveCount(2)
			->and($result[0]['collection'])->toBe('otherItems');

		$descriptor = $result[1];
		expect($descriptor['plugin'])->toBe('mcp')
			->and($descriptor['collection'])->toBe('mcpAbilities')
			->and($descriptor['collection'])->toMatch('/^[a-z][A-Za-z0-9]{2,63}$/')
			->and($descriptor['singleton'])->toBe('mcpAbility')
			->and($descriptor['realm_read'])->toBe('mcp.php')
			->and($descriptor['schema'])->toBe('schema/mcp.schema.yaml')
			->and($descriptor['handlers']['list'])->toBeCallable()
			->and($descriptor['handlers']['get'])->toBeCallable();

		$GLOBALS['mcp_unit_state']['settings']['auth_method'] = '1';
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = fn () => 25;
		$GLOBALS['mcp_unit_state']['realms'] = [1 => [125, 15], 2 => [125, 3], 3 => [15]];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = static function (string $sql) : array {
			if (str_contains($sql, 'FROM plugin_hooks')) {
				return [['name' => 'site-tools', 'file' => 'setup.php', 'function' => 'mcp_unit_register_hyphenated_ability']];
			}

			return str_contains($sql, 'FROM plugin_mcp_ability') ? [['id' => 'site-tools-list-items', 'exposed' => '1']] : [];
		};
		mcp_exposure_map(true);
		expect(($descriptor['handlers']['list'])([]))->toBe([])
			->and(($descriptor['handlers']['list'])(['user_id' => 3]))->toBe([])
			->and(($descriptor['handlers']['get'])('cacti-get-system-info', ['user_id' => 2]))->toBeNull();

		$listed = ($descriptor['handlers']['list'])(['user_id' => 1]);
		expect($listed)->not->toBeEmpty()
			->and(array_column($listed, 'namespace', 'id')['site-tools-list-items'])->toBe('site-tools')
			->and(array_column($listed, 'id'))->toContain('cacti-get-system-info');

		$found = ($descriptor['handlers']['get'])('cacti-get-system-info', ['user_id' => 1]);
		expect($found)->toBeArray()
			->and($found['id'])->toBe('cacti-get-system-info')
			->and($found['name'])->toBe('mcpAbilities/cacti-get-system-info')
			->and(($descriptor['handlers']['get'])('does-not-exist', ['user_id' => 1]))->toBeNull()
			->and(($descriptor['handlers']['get'])('', ['user_id' => 1]))->toBeNull();
	});
});
