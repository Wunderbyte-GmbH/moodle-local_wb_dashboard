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

/**
 * Capabilities for local_wb_dashboard.
 *
 * This is a coarse gate only. Each data source enforces its own object-level
 * access (e.g. reportbuilder_source calls report_access::require_can_view()).
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$capabilities = [
    // Exempts a user from locked page filters (lockedfilters setting). Users
    // without it get every mapped filter key forced to their own profile field
    // value on all dashboard data.
    'local/wb_dashboard:ignorelockedfilters' => [
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Configure per-chart colour overrides via the chart settings gear. This is
    // authoring config shared by all viewers, so it is limited to managers.
    'local/wb_dashboard:configurecharts' => [
        'riskbitmask'  => RISK_CONFIG,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Read custom report data through dashboard widgets without being in the
    // report's audience (so the core report UI stays closed). Only takes
    // effect for users with at least one locked filter, whose values are then
    // forced on every query; see local\access\report_access. Granted to no
    // role by default.
    'local/wb_dashboard:viewreportdata' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [],
    ],
];
