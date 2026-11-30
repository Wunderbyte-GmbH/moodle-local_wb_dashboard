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

namespace local_wb_dashboard\local\source;

/**
 * A source whose result may depend on the viewing user.
 *
 * Shaped data and filter options are cached application-wide. A source that
 * can return different data to different users for the same parameters and
 * constraints implements this interface, so the cache entry is kept per user
 * whenever that is the case.
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface user_dependent_source {
    /**
     * Whether the result for these parameters depends on the current user.
     *
     * @param array $sourceparams Allowlisted source parameters.
     * @return bool
     */
    public function is_user_dependent(array $sourceparams): bool;
}
