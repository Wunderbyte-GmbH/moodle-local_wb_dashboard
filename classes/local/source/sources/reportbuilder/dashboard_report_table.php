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

namespace local_wb_dashboard\local\source\sources\reportbuilder;

use core_reportbuilder\local\helpers\database;
use core_reportbuilder\table\custom_report_table_view;

/**
 * Custom report table that applies dashboard filter values in memory.
 *
 * Core's report tables read the filter values from the viewing user's stored
 * filter state. Writing the dashboard's values there (and restoring them
 * afterwards) races between the parallel requests of one page and lets a
 * user's personal report filters leak into the shared chart cache. This table
 * never touches that state: it ignores the stored values and builds the filter
 * SQL from exactly the values it was created with.
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dashboard_report_table extends custom_report_table_view {
    /** @var array Filter values for the table under construction (the parent constructor builds the SQL). */
    private static array $pendingvalues = [];

    /**
     * Create the table for a report with the given filter-form values applied.
     *
     * @param int $reportid
     * @param array $filtervalues Report-native filter values, see reportbuilder_source::build_filter_values().
     * @param string $download Dataformat name when downloading.
     * @return self
     */
    public static function create_with_filters(int $reportid, array $filtervalues, string $download = ''): self {
        self::$pendingvalues = $filtervalues;
        try {
            return static::create($reportid, $download);
        } finally {
            self::$pendingvalues = [];
        }
    }

    /**
     * Initialise the table SQL with the dashboard's filter values instead of
     * the user's stored ones.
     *
     * @param string $fields
     * @param string $from
     * @param array $joins
     * @param string $where
     * @param array $params
     * @param array $groupby
     */
    protected function init_sql(
        string $fields,
        string $from,
        array $joins,
        string $where,
        array $params,
        array $groupby = []
    ): void {
        $wheres = $where !== '' ? ["({$where})"] : [];

        $index = 0;
        foreach ($this->report->get_active_filters() as $filter) {
            $prefix = 'wbd' . $index++;
            $filterclass = $filter->get_filter_class();
            [$filtersql, $filterparams] = $filterclass::create($filter)->get_sql_filter(self::$pendingvalues);
            if ($filtersql === '') {
                continue;
            }
            if (!empty($filterparams)) {
                [$filtersql, $filterparams] = database::sql_replace_parameters(
                    $filtersql,
                    $filterparams,
                    static fn(string $param): string => "{$prefix}_{$param}"
                );
            }
            $joins = array_merge($joins, $filter->get_joins());
            $wheres[] = "({$filtersql})";
            $params = array_merge($params, $filterparams);
        }

        // The parent skips the stored user filters while "editing"; the flag is
        // only flipped for this call, so sorting and output behave as in a view.
        $editing = $this->editing;
        $this->editing = true;
        try {
            parent::init_sql($fields, $from, $joins, implode(' AND ', $wheres), $params, $groupby);
        } finally {
            $this->editing = $editing;
        }
    }
}
