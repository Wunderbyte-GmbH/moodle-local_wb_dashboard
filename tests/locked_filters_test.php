<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_wb_dashboard;

use core_reportbuilder\generator;
use core_user\reportbuilder\datasource\users;
use local_wb_dashboard\external\get_chart_data;
use local_wb_dashboard\local\filter\locked_filters;

/**
 * Tests for locked filters: mapping resolution and server-side enforcement.
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_wb_dashboard\local\filter\locked_filters
 * @covers     \local_wb_dashboard\local\source\pipeline
 */
final class locked_filters_test extends \advanced_testcase {
    /**
     * Create the "region" profile field the mappings point at.
     */
    private function create_region_field(): void {
        $this->getDataGenerator()->create_custom_profile_field([
            'datatype' => 'text',
            'shortname' => 'region',
            'name' => 'Region',
        ]);
    }

    /**
     * Turn an associative array into the WS name/value pair list.
     *
     * @param array $params
     * @return array
     */
    private function pairs(array $params): array {
        $pairs = [];
        foreach ($params as $name => $value) {
            $pairs[] = ['name' => $name, 'value' => (string)$value];
        }
        return $pairs;
    }

    /**
     * Create a users report (fullname column, firstname filter) every user may view.
     *
     * @return int Report id.
     */
    private function create_users_report(): int {
        /** @var generator $rbgenerator */
        $rbgenerator = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $report = $rbgenerator->create_report(['name' => 'Locked', 'source' => users::class, 'default' => 0]);
        $rbgenerator->create_column(['reportid' => $report->get('id'), 'uniqueidentifier' => 'user:fullname']);
        $rbgenerator->create_filter(['reportid' => $report->get('id'), 'uniqueidentifier' => 'user:firstname']);
        $rbgenerator->create_audience(['reportid' => $report->get('id'), 'configdata' => []]);
        return (int)$report->get('id');
    }

    public function test_mappings_parses_setting_lines(): void {
        $this->resetAfterTest();

        set_config('lockedfilters', "region=region\n\njunkline\n dept = department \n?!=x\nnokey=", 'local_wb_dashboard');

        $this->assertSame([
            'region' => ['field' => 'region', 'roles' => []],
            'dept' => ['field' => 'department', 'roles' => []],
        ], locked_filters::mappings());
    }

    public function test_mappings_parses_role_scope_suffix(): void {
        $this->resetAfterTest();

        set_config(
            'lockedfilters',
            "region=region|regionalmanager\nasl=asl | aslmanager , supervisor \ndept=department|",
            'local_wb_dashboard'
        );

        $this->assertSame([
            'region' => ['field' => 'region', 'roles' => ['regionalmanager']],
            'asl' => ['field' => 'asl', 'roles' => ['aslmanager', 'supervisor']],
            // A trailing pipe with no roles behaves like no suffix.
            'dept' => ['field' => 'department', 'roles' => []],
        ], locked_filters::mappings());
    }

    public function test_role_scoped_lock_applies_only_to_assigned_roles(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_region_field();
        // Region is locked only for the "regionalmanager" role.
        set_config('lockedfilters', 'region=region|regionalmanager', 'local_wb_dashboard');

        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'regionalmanager', 'archetype' => '']);

        // A regional manager gets region locked to their own profile value.
        $manager = $this->getDataGenerator()->create_user(['profile_field_region' => 'south']);
        role_assign($roleid, $manager->id, \context_system::instance());
        $this->assertSame(['region' => 'south'], locked_filters::for_user((int)$manager->id));

        // A user without the role is not locked at all.
        $other = $this->getDataGenerator()->create_user(['profile_field_region' => 'north']);
        $this->assertSame([], locked_filters::for_user((int)$other->id));

        // A role name that does not exist locks nobody (fail: applies to no one).
        set_config('lockedfilters', 'region=region|ghostrole', 'local_wb_dashboard');
        $this->assertSame([], locked_filters::for_user((int)$manager->id));
    }

    public function test_mixed_role_scopes_lock_independent_keys_per_role(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        $this->getDataGenerator()->create_custom_profile_field([
            'datatype' => 'text', 'shortname' => 'asl', 'name' => 'ASL',
        ]);
        set_config(
            'lockedfilters',
            "region=region|regionalmanager\nasl=asl|aslmanager",
            'local_wb_dashboard'
        );
        $regionrole = $this->getDataGenerator()->create_role(['shortname' => 'regionalmanager', 'archetype' => '']);
        $this->getDataGenerator()->create_role(['shortname' => 'aslmanager', 'archetype' => '']);

        // Regional manager: region locked, ASL free (can still choose it).
        $manager = $this->getDataGenerator()->create_user([
            'profile_field_region' => 'south', 'profile_field_asl' => '3',
        ]);
        role_assign($regionrole, $manager->id, \context_system::instance());
        $this->assertSame(['region' => 'south'], locked_filters::for_user((int)$manager->id));
    }

    public function test_for_user_returns_profile_value_without_capability(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        set_config('lockedfilters', 'region=region', 'local_wb_dashboard');

        $user = $this->getDataGenerator()->create_user(['profile_field_region' => 'south']);
        $this->assertSame(['region' => 'south'], locked_filters::for_user((int)$user->id));

        // An empty profile field stays in the map with '' (callers fail closed).
        $unset = $this->getDataGenerator()->create_user(['profile_field_region' => '']);
        $this->assertSame(['region' => ''], locked_filters::for_user((int)$unset->id));
    }

    public function test_capability_exempts_user(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        set_config('lockedfilters', 'region=region', 'local_wb_dashboard');

        $user = $this->getDataGenerator()->create_user(['profile_field_region' => 'south']);
        $roleid = $this->getDataGenerator()->create_role(['archetype' => '']);
        assign_capability('local/wb_dashboard:ignorelockedfilters', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());

        $this->assertSame([], locked_filters::for_user((int)$user->id));

        // Admins are exempt implicitly.
        $this->assertSame([], locked_filters::for_user((int)get_admin()->id));
    }

    public function test_pipeline_forces_locked_value_over_client_submission(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        // Lock the report's "firstname" filter key to the region profile field.
        set_config('lockedfilters', 'firstname=region', 'local_wb_dashboard');

        $ann = $this->getDataGenerator()->create_user(
            ['firstname' => 'Ann', 'lastname' => 'One', 'profile_field_region' => 'Ann']
        );
        $this->getDataGenerator()->create_user(['firstname' => 'Bob', 'lastname' => 'Two']);
        $reportid = $this->create_users_report();

        $this->setUser($ann);
        // Ann tries to see Bob's rows: the submitted value must be discarded.
        $result = $this->execute_signed(get_chart_data::class, [
            'reportbuilder',
            'bar',
            $this->pairs([
                'report' => $reportid,
                'categoryfield' => 'user:fullname',
                'valuefield' => 'user:fullname',
            ]),
            [['key' => 'firstname', 'type' => 'text', 'value' => 'Bob']],
            '',
            '',
        ]);

        $config = json_decode($result['payload'], true);
        $this->assertSame(['Ann One'], $config['data']['labels']);
    }

    public function test_pipeline_fails_closed_without_profile_value(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        set_config('lockedfilters', 'firstname=region', 'local_wb_dashboard');

        $user = $this->getDataGenerator()->create_user();
        $reportid = $this->create_users_report();

        $this->setUser($user);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:lockedfilternovalue', 'local_wb_dashboard', 'firstname'));
        $this->execute_signed(get_chart_data::class, [
            'reportbuilder',
            'bar',
            $this->pairs([
                'report' => $reportid,
                'categoryfield' => 'user:fullname',
                'valuefield' => 'user:fullname',
            ]),
            [],
            '',
            '',
        ]);
    }

    public function test_chartfilter_shortcode_renders_static_value_when_locked(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        set_config('lockedfilters', 'region=region', 'local_wb_dashboard');

        $args = ['key' => 'region', 'type' => 'select', 'label' => 'Region', 'options' => 'north:North,south:South'];
        $env = (object)['context' => \context_system::instance()];
        $next = static fn(): string => '';

        // Locked user: static value with the option's label, no control.
        $user = $this->getDataGenerator()->create_user(['profile_field_region' => 'south']);
        $this->setUser($user);
        $html = shortcodes::chartfilter('chartfilter', $args, null, $env, $next);
        $this->assertStringContainsString('South', $html);
        $this->assertStringNotContainsString('<select', $html);

        // Locked user + hidewhenlocked: nothing at all.
        $hidden = shortcodes::chartfilter('chartfilter', $args + ['hidewhenlocked' => '1'], null, $env, $next);
        $this->assertSame('', $hidden);

        // Exempt user: the normal select.
        $this->setAdminUser();
        $html = shortcodes::chartfilter('chartfilter', $args, null, $env, $next);
        $this->assertStringContainsString('<select', $html);
    }

    public function test_chartfilter_shortcode_emits_cascade_only_when_parent_is_free(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        set_config('lockedfilters', 'region=region', 'local_wb_dashboard');
        $this->setAdminUser();
        $reportid = $this->create_users_report();

        $args = [
            'key' => 'name', 'type' => 'select', 'label' => 'Name',
            'report' => (string)$reportid, 'optionsfield' => 'firstname', 'cascadefrom' => 'region',
        ];
        $env = (object)['context' => \context_system::instance()];
        $next = static fn(): string => '';

        // Exempt user: region is free, so the select cascades from it (the data
        // attributes are what the cascadeselect module boots from; the {{#js}}
        // block itself goes to $PAGE->requires, not into the returned HTML).
        $html = shortcodes::chartfilter('chartfilter', $args, null, $env, $next);
        $this->assertStringContainsString('data-cascadefrom="region"', $html);
        $this->assertStringContainsString('data-optionsargs=', $html);
        $this->assertStringContainsString('&quot;field&quot;:&quot;firstname&quot;', $html);

        // Locked user: region never changes on the client, so no cascade.
        $this->setUser($this->getDataGenerator()->create_user(['profile_field_region' => 'south']));
        $html = shortcodes::chartfilter('chartfilter', $args, null, $env, $next);
        $this->assertStringContainsString('<select', $html);
        $this->assertStringNotContainsString('data-cascadefrom', $html);
        $this->assertStringNotContainsString('data-optionsargs', $html);

        // Static options: nothing to re-fetch, so no cascade either.
        $this->setAdminUser();
        $static = ['key' => 'name', 'type' => 'select', 'options' => 'a:A,b:B', 'cascadefrom' => 'region'];
        $html = shortcodes::chartfilter('chartfilter', $static, null, $env, $next);
        $this->assertStringNotContainsString('data-cascadefrom', $html);

        // Several parents: a locked one drops out of the list, the free ones stay.
        $args['cascadefrom'] = 'region,lastname';
        $this->setUser($this->getDataGenerator()->create_user(['profile_field_region' => 'south']));
        $html = shortcodes::chartfilter('chartfilter', $args, null, $env, $next);
        $this->assertStringContainsString('data-cascadefrom="lastname"', $html);
    }

    public function test_pipeline_leaves_exempt_users_untouched(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        set_config('lockedfilters', 'firstname=region', 'local_wb_dashboard');

        $this->getDataGenerator()->create_user(['firstname' => 'Ann', 'lastname' => 'One']);
        $this->getDataGenerator()->create_user(['firstname' => 'Bob', 'lastname' => 'Two']);
        $reportid = $this->create_users_report();

        $this->setAdminUser();
        $result = $this->execute_signed(get_chart_data::class, [
            'reportbuilder',
            'bar',
            $this->pairs([
                'report' => $reportid,
                'categoryfield' => 'user:fullname',
                'valuefield' => 'user:fullname',
            ]),
            [['key' => 'firstname', 'type' => 'text', 'value' => 'Bob']],
            '',
            '',
        ]);

        $config = json_decode($result['payload'], true);
        $this->assertSame(['Bob Two'], $config['data']['labels']);
    }

    /**
     * A locked key the requested report has no filter for must abort the
     * request instead of silently returning unfiltered data.
     */
    public function test_pipeline_fails_closed_when_report_cannot_apply_locked_key(): void {
        $this->resetAfterTest();
        $this->create_region_field();
        // The users report only has a "firstname" filter: "region" is unmapped.
        set_config('lockedfilters', 'region=region', 'local_wb_dashboard');

        $ann = $this->getDataGenerator()->create_user(['firstname' => 'Ann', 'profile_field_region' => 'North']);
        $reportid = $this->create_users_report();
        $this->setUser($ann);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:lockedfilternotsupported', 'local_wb_dashboard', 'region'));
        $this->execute_signed(get_chart_data::class, [
            'reportbuilder',
            'bar',
            $this->pairs([
                'report' => $reportid,
                'categoryfield' => 'user:fullname',
                'valuefield' => 'user:fullname',
            ]),
            [],
            '',
            '',
        ]);
    }

    /**
     * Dashboard queries neither use nor change the filters the user saved on
     * the report itself.
     */
    public function test_pipeline_ignores_and_preserves_stored_report_filters(): void {
        $this->resetAfterTest();
        $this->getDataGenerator()->create_user(['firstname' => 'Ann', 'lastname' => 'One']);
        $this->getDataGenerator()->create_user(['firstname' => 'Bob', 'lastname' => 'Two']);
        $reportid = $this->create_users_report();
        $this->setAdminUser();

        // The viewer saved a personal filter on the report matching nobody.
        $stored = [
            'user:firstname_operator' => \core_reportbuilder\local\filters\text::IS_EQUAL_TO,
            'user:firstname_value' => 'Nobody',
        ];
        \core_reportbuilder\local\helpers\user_filter_manager::set($reportid, $stored);

        $result = $this->execute_signed(get_chart_data::class, [
            'reportbuilder',
            'bar',
            $this->pairs([
                'report' => $reportid,
                'categoryfield' => 'user:fullname',
                'valuefield' => 'user:fullname',
            ]),
            [['key' => 'firstname', 'type' => 'text', 'value' => 'Bob']],
            '',
            '',
        ]);

        $config = json_decode($result['payload'], true);
        $this->assertSame(['Bob Two'], $config['data']['labels']);
        $this->assertEquals($stored, \core_reportbuilder\local\helpers\user_filter_manager::get($reportid));
    }

    /**
     * A report result above the maxreportrows setting is refused, not truncated.
     */
    public function test_pipeline_refuses_results_above_the_row_cap(): void {
        $this->resetAfterTest();
        $this->getDataGenerator()->create_user(['firstname' => 'Ann', 'lastname' => 'One']);
        $this->getDataGenerator()->create_user(['firstname' => 'Bob', 'lastname' => 'Two']);
        $reportid = $this->create_users_report();
        $this->setAdminUser();
        set_config('maxreportrows', 1, 'local_wb_dashboard');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:toomanyrows', 'local_wb_dashboard', 1));
        $this->execute_signed(get_chart_data::class, [
            'reportbuilder',
            'bar',
            $this->pairs([
                'report' => $reportid,
                'categoryfield' => 'user:fullname',
                'valuefield' => 'user:fullname',
            ]),
            [],
            '',
            '',
        ]);
    }

    /**
     * The uncached-run limiter is off by default and blocks once the per-user
     * limit of the current minute is used up.
     */
    public function test_run_limiter_blocks_above_the_configured_limit(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());

        // Off by default: any number of runs passes.
        for ($i = 0; $i < 5; $i++) {
            \local_wb_dashboard\local\source\run_limiter::register();
        }

        set_config('maxuncachedruns', 2, 'local_wb_dashboard');
        \local_wb_dashboard\local\source\run_limiter::register();
        \local_wb_dashboard\local\source\run_limiter::register();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:toomanyruns', 'local_wb_dashboard'));
        \local_wb_dashboard\local\source\run_limiter::register();
    }

    /**
     * A definition that differs from what the shortcode signed is refused:
     * another report, or the fixed filters dropped.
     */
    public function test_tampered_definition_is_refused(): void {
        $this->resetAfterTest();
        $this->getDataGenerator()->create_user(['firstname' => 'Ann', 'lastname' => 'One']);
        $reportid = $this->create_users_report();
        $this->setAdminUser();

        $pairs = $this->pairs([
            'report' => $reportid,
            'categoryfield' => 'user:fullname',
            'valuefield' => 'user:fullname',
        ]);
        $fixed = [['key' => 'firstname', 'type' => 'select', 'value' => 'Ann']];
        $signature = \local_wb_dashboard\local\security\definition_signer::sign_data('reportbuilder', $pairs, $fixed);

        // Untouched, the signed definition is served and the fixed filter applies.
        $result = get_chart_data::execute('reportbuilder', 'bar', $pairs, [], '', '', true, 0.0, $fixed, $signature);
        $this->assertSame(['Ann One'], json_decode($result['payload'], true)['data']['labels']);

        // Dropping the fixed filter invalidates the signature.
        try {
            get_chart_data::execute('reportbuilder', 'bar', $pairs, [], '', '', true, 0.0, [], $signature);
            $this->fail('A definition without its fixed filters must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:invalidsignature', $e->errorcode);
        }

        // So does a missing signature.
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:invalidsignature', 'local_wb_dashboard'));
        get_chart_data::execute('reportbuilder', 'bar', $pairs);
    }

    /**
     * local/wb_dashboard:viewreportdata lets a locked user read a report
     * through the dashboard without being in its audience; without a lock, or
     * without the capability, the report stays closed.
     */
    public function test_capability_opens_reports_to_locked_users_only(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_region_field();
        set_config('lockedfilters', 'firstname=region', 'local_wb_dashboard');

        // A report nobody is in the audience of.
        /** @var generator $rbgenerator */
        $rbgenerator = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $report = $rbgenerator->create_report(['name' => 'Closed', 'source' => users::class, 'default' => 0]);
        $rbgenerator->create_column(['reportid' => $report->get('id'), 'uniqueidentifier' => 'user:fullname']);
        $rbgenerator->create_filter(['reportid' => $report->get('id'), 'uniqueidentifier' => 'user:firstname']);

        $ann = $this->getDataGenerator()->create_user(
            ['firstname' => 'Ann', 'lastname' => 'One', 'profile_field_region' => 'Ann']
        );
        $this->getDataGenerator()->create_user(['firstname' => 'Bob', 'lastname' => 'Two']);
        $this->setUser($ann);

        // Locked, but neither audience nor capability: no access.
        $this->assertFalse(\local_wb_dashboard\local\access\report_access::can_view($report));
        $this->assertFalse(\core_reportbuilder\permission::can_view_report($report));

        // With the capability the dashboard opens, restricted to the locked value...
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'user'], MUST_EXIST);
        assign_capability('local/wb_dashboard:viewreportdata', CAP_ALLOW, $roleid, \context_system::instance());
        $this->assertTrue(\local_wb_dashboard\local\access\report_access::can_view($report));
        $result = $this->execute_signed(get_chart_data::class, [
            'reportbuilder',
            'bar',
            $this->pairs([
                'report' => $report->get('id'),
                'categoryfield' => 'user:fullname',
                'valuefield' => 'user:fullname',
            ]),
        ]);
        $this->assertSame(['Ann One'], json_decode($result['payload'], true)['data']['labels']);

        // ...while the core report UI stays closed.
        $this->assertFalse(\core_reportbuilder\permission::can_view_report($report));

        // Without any lock applying to the user the capability opens nothing.
        set_config('lockedfilters', '', 'local_wb_dashboard');
        $this->assertFalse(\local_wb_dashboard\local\access\report_access::can_view($report));
    }

    /**
     * Call a dashboard web service the way a server-rendered widget does: with
     * the signature of its definition.
     *
     * @param string $class External function class.
     * @param array $args Positional arguments of its execute() method.
     * @return array
     */
    private function execute_signed(string $class, array $args): array {
        $named = [];
        foreach ((new \ReflectionMethod($class, 'execute'))->getParameters() as $index => $parameter) {
            if (array_key_exists($index, $args)) {
                $named[$parameter->getName()] = $args[$index];
            }
        }
        $signer = \local_wb_dashboard\local\security\definition_signer::class;
        $named['signature'] = $class === \local_wb_dashboard\external\get_filter_options::class
            ? $signer::sign_options(
                $named['source'],
                $named['sourceparams'] ?? [],
                $named['field'] ?? '',
                $named['groupfield'] ?? ''
            )
            : $signer::sign_data($named['source'], $named['sourceparams'] ?? [], $named['fixedfilters'] ?? []);
        return $class::execute(...$named);
    }
}
