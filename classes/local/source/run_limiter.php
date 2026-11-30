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

use cache;
use cache_store;
use moodle_exception;

/**
 * Per-user limit on uncached report runs.
 *
 * Results served from the cache cost nothing, so only cache misses — requests
 * that actually run a report — are counted. Client-chosen filter values produce
 * new cache keys at will; this bounds how often one user can force a run.
 *
 * The limit is the maxuncachedruns admin setting (runs per user per minute);
 * 0 or unset switches the limiter off. The counter is a read-modify-write on a
 * shared cache, so under parallel requests it is approximate: enough to stop a
 * loop, not an exact quota.
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_limiter {
    /** @var int Length of the counting window in seconds. */
    private const WINDOW = 60;

    /**
     * Count one uncached report run for the current user.
     *
     * @throws moodle_exception When the user exceeded the configured limit.
     */
    public static function register(): void {
        global $USER;

        $limit = (int)get_config('local_wb_dashboard', 'maxuncachedruns');
        if ($limit <= 0) {
            return;
        }

        // One entry per user, overwritten when the window rolls over, so the
        // counter itself cannot grow.
        $cache = cache::make_from_params(cache_store::MODE_APPLICATION, 'local_wb_dashboard', 'uncachedruns');
        $key = 'u' . (int)$USER->id;
        $window = intdiv(time(), self::WINDOW);

        $state = $cache->get($key);
        $count = (is_array($state) && ($state['window'] ?? null) === $window) ? (int)$state['count'] : 0;
        if ($count >= $limit) {
            throw new moodle_exception('error:toomanyruns', 'local_wb_dashboard');
        }
        $cache->set($key, ['window' => $window, 'count' => $count + 1]);
    }
}
