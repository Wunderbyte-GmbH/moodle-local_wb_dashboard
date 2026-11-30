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

namespace local_wb_dashboard\local\access;

use context_system;
use core_reportbuilder\exception\report_access_exception;
use core_reportbuilder\local\models\report;
use core_reportbuilder\local\report\base;
use core_reportbuilder\permission;
use local_wb_dashboard\local\filter\locked_filters;

/**
 * Decides whether the current user may read a custom report through the dashboard.
 *
 * Two ways lead in:
 *
 * - The user may view the report in Report Builder itself (audience or the
 *   core view/edit capabilities). This is unrestricted access to the report,
 *   in the dashboard and in the core report UI alike.
 * - The user holds local/wb_dashboard:viewreportdata and at least one locked
 *   filter applies to them. This is the path for row-restricted users: they
 *   are NOT in the report's audience, so the core report UI stays closed, and
 *   the dashboard only ever returns rows matching their locked values — a
 *   report that cannot apply a locked key is refused by the source (see
 *   reportbuilder_source::build_filter_values()). A capability holder without
 *   any lock would be unrestricted, so the capability alone opens nothing.
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_access {
    /** @var string Capability for locked users to read report data through dashboards only. */
    public const CAPABILITY = 'local/wb_dashboard:viewreportdata';

    /**
     * Whether the current user may read the report through the dashboard.
     *
     * @param report $persistent
     * @return bool
     */
    public static function can_view(report $persistent): bool {
        global $CFG;

        if ($persistent->get('type') !== base::TYPE_CUSTOM_REPORT) {
            return false;
        }
        if (permission::can_view_report($persistent)) {
            return true;
        }
        return !empty($CFG->enablecustomreports)
            && has_capability(self::CAPABILITY, context_system::instance())
            && !empty(locked_filters::for_current_user());
    }

    /**
     * Require dashboard access to the report.
     *
     * @param report $persistent
     * @throws report_access_exception
     */
    public static function require_can_view(report $persistent): void {
        if (!self::can_view($persistent)) {
            throw new report_access_exception();
        }
    }
}
