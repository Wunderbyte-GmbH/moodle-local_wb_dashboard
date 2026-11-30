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

use core_reportbuilder\local\filters\date;
use core_reportbuilder\local\filters\number;
use core_reportbuilder\local\filters\select;
use core_reportbuilder\local\filters\text;
use core_reportbuilder\local\filters\user as userfilter;
use core_reportbuilder\manager;
use local_wb_dashboard\local\access\report_access;
use local_wb_dashboard\local\dto\chart_data;
use local_wb_dashboard\local\dto\filter_constraint;
use local_wb_dashboard\local\source\aggregating_source;
use local_wb_dashboard\local\source\grouped_option_provider_interface;
use local_wb_dashboard\local\source\option_provider_interface;
use local_wb_dashboard\local\source\shapable_source;
use local_wb_dashboard\local\source\shaping\shaper;
use local_wb_dashboard\local\source\user_dependent_source;

/**
 * Report Builder data source.
 *
 * A dataset is a Report Builder report; this class only provides data access
 * (load rows, resolve field names, label datasets). The shaping itself lives in
 * the shared shaping strategies — see {@see shaper} — so this source supports
 * every shaping mode (multi-report totals, two-report delta, rows) without
 * shaping code of its own.
 *
 * Filters are applied the report-native way: constraints are translated into the
 * report's own filter values and applied in memory by {@see dashboard_report_table};
 * the user's stored filter state of the report is never read or written.
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reportbuilder_source implements aggregating_source, grouped_option_provider_interface, option_provider_interface,
        shapable_source, user_dependent_source {
    /** @var int Maximum number of reports one request may run (the id list is client-supplied). */
    private const MAX_REPORTS = 50;

    /** @var int Default cap for options derived by scanning report rows. */
    private const MAX_DYNAMIC_OPTIONS = 500;

    /**
     * How many distinct options a row scan may collect before it stops.
     *
     * A dropdown over a large population (every user of a site, say) needs a
     * higher cap than the default, so the maxfilteroptions admin setting
     * raises or lowers it; a missing or nonsensical value keeps the default.
     *
     * @return int
     */
    private function max_options(): int {
        $configured = (int)get_config('local_wb_dashboard', 'maxfilteroptions');
        return $configured > 0 ? $configured : self::MAX_DYNAMIC_OPTIONS;
    }

    #[\Override]
    public static function get_name(): string {
        return 'reportbuilder';
    }

    #[\Override]
    public function required_params(): array {
        return [
            'idbase', 'fieldbase', 'idtotal', 'fieldtotal',
            'report', 'categoryfield', 'idfield', 'valuefield', 'valuefields', 'valuelabels', 'remainderof', 'remainderlabel',
            'normalize', 'stackfield', 'aggregation',
            'reports',
            'top', 'order',
        ];
    }

    #[\Override]
    public function get_supported_filter_keys(array $sourceparams): array {
        $keys = [];
        foreach ($this->report_ids($sourceparams) as $reportid) {
            $report = manager::get_report_from_id($reportid);
            foreach ($report->get_active_filters() as $filter) {
                foreach (self::filter_aliases($filter->get_unique_identifier()) as $alias) {
                    $keys[$alias] = $alias;
                }
            }
        }
        return array_values($keys);
    }

    /**
     * All logical keys a report filter answers to: the full unique identifier,
     * the friendly name after the entity prefix and — for custom field and
     * user profile field filters — the bare field shortname, mirroring how
     * {@see reporthandler::resolve_field_name} resolves columns.
     *
     * @param string $uid The filter's unique identifier (e.g. "course:customfield_region").
     * @return string[] Aliases in original case (e.g. the uid, "customfield_region", "region").
     */
    private static function filter_aliases(string $uid): array {
        $aliases = [$uid];
        if (($pos = strpos($uid, ':')) !== false) {
            $short = substr($uid, $pos + 1);
            $aliases[] = $short;
            foreach (['customfield_', 'profilefield_'] as $prefix) {
                if (strpos($short, $prefix) === 0 && strlen($short) > strlen($prefix)) {
                    $aliases[] = substr($short, strlen($prefix));
                }
            }
        }
        return $aliases;
    }

    #[\Override]
    public function get_filter_options(array $sourceparams, string $field, array $constraints = []): array {
        // Preferred: the report's own select filter declares its options. Those
        // values are guaranteed to pass core's select-filter validation.
        $declared = [];
        foreach ($this->report_ids($sourceparams) as $reportid) {
            foreach ($this->declared_filter_options($reportid, $field) as $value => $label) {
                $declared[(string)$value] = format_string((string)$label);
            }
        }

        $options = $declared;
        if (empty($declared) || !empty($constraints)) {
            // Declared options are static, so a constrained lookup must scan the
            // (constrained) rows; also the fallback for text filters.
            $rowvalues = [];
            foreach ($this->report_ids($sourceparams) as $reportid) {
                foreach ($this->distinct_column_values($reportid, $field, $constraints) as $value) {
                    $rowvalues[$value] = $value;
                }
            }
            \core_collator::asort($rowvalues);
            $options = $this->reconcile_with_declared($rowvalues, $declared);
        }

        $result = [];
        foreach ($options as $value => $label) {
            $result[] = ['value' => (string)$value, 'label' => (string)$label];
        }
        return $result;
    }

    /**
     * Narrow declared select-filter options to those present in scanned rows.
     *
     * Declared options keep their keys/labels/order (so values stay valid
     * constraint values); an entry survives when its key or its label appears
     * among the row values. Without declared options — or when nothing
     * matches — the row values are used as they are.
     *
     * @param array<string, string> $rowvalues value => value, distinct formatted cell values.
     * @param array<string, string> $declared value => label, the report filter's declared options.
     * @return array<string, string> value => label
     */
    private function reconcile_with_declared(array $rowvalues, array $declared): array {
        if (empty($declared) || empty($rowvalues)) {
            return $rowvalues;
        }
        $present = [];
        foreach ($rowvalues as $value) {
            $present[\core_text::strtolower((string)$value)] = true;
        }
        $matched = [];
        foreach ($declared as $value => $label) {
            $byvalue = isset($present[\core_text::strtolower((string)$value)]);
            $bylabel = isset($present[\core_text::strtolower((string)$label)]);
            if ($byvalue || $bylabel) {
                $matched[$value] = $label;
            }
        }
        return empty($matched) ? $rowvalues : $matched;
    }

    /**
     * Options declared by the report's own filter for the given key, if that
     * filter is (a subclass of) core's select filter.
     *
     * @param int $reportid
     * @param string $field Logical filter key (full identifier or short name).
     * @return array value => label ('' if the key maps to no select filter).
     */
    private function declared_filter_options(int $reportid, string $field): array {
        $report = manager::get_report_from_id($reportid);
        $needle = strtolower($field);

        foreach ($report->get_active_filters() as $filter) {
            $aliases = array_map('strtolower', self::filter_aliases($filter->get_unique_identifier()));
            if (!in_array($needle, $aliases, true)) {
                continue;
            }
            if (!is_a($filter->get_filter_class(), select::class, true)) {
                return [];
            }
            $options = (array)$filter->get_options();
            // Flatten grouped (selectgroups-style) options.
            if (count($options) !== count($options, COUNT_RECURSIVE)) {
                $options = array_merge(...array_values($options));
            }
            return $options;
        }
        return [];
    }

    /**
     * Distinct formatted values of one report column, capped.
     *
     * Formatted cell output may contain markup (e.g. linked names); tags are
     * stripped so the option value matches what a text filter compares against.
     *
     * @param int $reportid
     * @param string $field Logical field name.
     * @param filter_constraint[] $constraints Applied report-natively before scanning.
     * @return string[]
     */
    private function distinct_column_values(int $reportid, string $field, array $constraints = []): array {
        $rows = $this->load_rows($reportid, $constraints);
        if (empty($rows)) {
            return [];
        }

        $rowkey = reporthandler::resolve_field_name($reportid, $field, (array)reset($rows));
        $values = [];
        foreach ($rows as $row) {
            $row = (array)$row;
            $value = trim(strip_tags((string)($row[$rowkey] ?? '')));
            if ($value === '' || isset($values[$value])) {
                continue;
            }
            $values[$value] = $value;
            if (count($values) >= $this->max_options()) {
                break;
            }
        }
        return array_values($values);
    }

    #[\Override]
    public function get_grouped_filter_options(
        array $sourceparams,
        string $groupfield,
        string $valuefield,
        string $scopevalue = '',
        array $constraints = []
    ): array {
        $needle = $scopevalue === '' ? '' : \core_text::strtolower(trim($scopevalue));

        // Collect distinct (group => value => label) pairs across every report,
        // reading the same formatted cell values a text filter compares against.
        $groups = [];
        $count = 0;
        foreach ($this->report_ids($sourceparams) as $reportid) {
            $rows = $this->load_rows($reportid, $constraints);
            if (empty($rows)) {
                continue;
            }
            $first = (array)reset($rows);
            $groupkey = reporthandler::resolve_field_name($reportid, $groupfield, $first);
            $valuekey = reporthandler::resolve_field_name($reportid, $valuefield, $first);

            foreach ($rows as $row) {
                $row = (array)$row;
                $group = trim(strip_tags((string)($row[$groupkey] ?? '')));
                $value = trim(strip_tags((string)($row[$valuekey] ?? '')));
                if ($group === '' || $value === '') {
                    continue;
                }
                if ($needle !== '' && \core_text::strtolower($group) !== $needle) {
                    continue;
                }
                if (isset($groups[$group][$value])) {
                    continue;
                }
                $groups[$group][$value] = $value;
                if (++$count >= $this->max_options()) {
                    break 2;
                }
            }
        }

        // Stable, collated order for both groups and their options.
        \core_collator::ksort($groups);
        $result = [];
        foreach ($groups as $grouplabel => $values) {
            \core_collator::asort($values);
            $options = [];
            foreach ($values as $value => $label) {
                $options[] = ['value' => (string)$value, 'label' => (string)$label];
            }
            $result[] = ['group' => (string)$grouplabel, 'options' => $options];
        }
        return $result;
    }

    #[\Override]
    public function require_access(array $sourceparams): void {
        foreach ($this->report_ids($sourceparams) as $reportid) {
            // Check the persistent before instantiating the report: a wrong id
            // (nonexistent, or a system-report row from reportbuilder_report)
            // must surface as a clear config error, not a deep core exception.
            try {
                $persistent = new \core_reportbuilder\local\models\report($reportid);
            } catch (\dml_missing_record_exception $e) {
                throw new \moodle_exception('error:invalidreportid', 'local_wb_dashboard');
            }
            if ($persistent->get('type') !== \core_reportbuilder\local\report\base::TYPE_CUSTOM_REPORT) {
                throw new \moodle_exception('error:invalidreportid', 'local_wb_dashboard');
            }
            report_access::require_can_view($persistent);
        }
    }

    /**
     * Whether a report's result depends on who is viewing it, so that it must
     * not be shared between users through the cache.
     *
     * Detects the case core offers out of the box: a condition using the user
     * filter's "current user" operator.
     *
     * @param array $sourceparams
     * @return bool
     */
    #[\Override]
    public function is_user_dependent(array $sourceparams): bool {
        foreach ($this->report_ids($sourceparams) as $reportid) {
            $report = manager::get_report_from_id($reportid);
            $values = $report->get_condition_values();
            foreach ($report->get_active_conditions(false) as $condition) {
                if (!is_a($condition->get_filter_class(), userfilter::class, true)) {
                    continue;
                }
                $operator = $values[$condition->get_unique_identifier() . '_operator'] ?? null;
                if ($operator !== null && (int)$operator === userfilter::USER_CURRENT) {
                    return true;
                }
            }
        }
        return false;
    }

    #[\Override]
    public function fetch(array $sourceparams, array $constraints): chart_data {
        return shaper::shape($this, $sourceparams, $constraints);
    }

    /**
     * Run a report with the recognized constraints applied as report-native
     * filter values.
     *
     * @param int|string $datasetid Report id.
     * @param filter_constraint[] $constraints
     * @return array Formatted report rows.
     */
    #[\Override]
    public function load_rows(int|string $datasetid, array $constraints): array {
        return $this->with_constraints((int)$datasetid, $constraints,
            static fn(reporthandler $handler): array => $handler->return_data());
    }

    /**
     * Run a callback against a report with the recognized constraints applied
     * as report-native filter values.
     *
     * The values are applied in memory only: the user's stored filter state of
     * the report is neither read nor written, so parallel requests cannot
     * interfere and personal report filters never reach the shared cache.
     *
     * @param int $reportid
     * @param filter_constraint[] $constraints
     * @param callable $query Receives the report handler, returns the rows.
     * @return array|null Whatever $query returned.
     */
    private function with_constraints(int $reportid, array $constraints, callable $query): ?array {
        $report = manager::get_report_from_id($reportid);
        $filtervalues = $this->build_filter_values($report, $constraints);
        return $query(new reporthandler($reportid, $filtervalues));
    }

    /**
     * Load the report's rows pre-grouped by the database.
     *
     * Same contract as {@see load_rows()} — same filters, same row keys — but
     * one row per group instead of one per report row. Field names have to be
     * resolved before any row exists, so they are matched against a synthetic
     * row of the report's column aliases; anything that does not resolve to a
     * real column aborts the push-down.
     *
     * @param int|string $datasetid Report id.
     * @param filter_constraint[] $constraints
     * @param string[] $groupfields
     * @param string[] $sumfields
     * @return array|null Grouped rows, or null when the report cannot be grouped.
     */
    #[\Override]
    public function load_grouped_rows(
        int|string $datasetid,
        array $constraints,
        array $groupfields,
        array $sumfields
    ): ?array {
        $reportid = (int)$datasetid;

        // resolve_field_name() matches a field against the columns present in a
        // sample row, so give it one keyed by every alias the report can emit.
        $samplerow = array_fill_keys(
            array_keys(manager::get_report_from_id($reportid)->get_active_columns_by_alias()),
            null
        );

        // Resolve every logical name to a column alias; an unresolved name comes
        // back unchanged and is rejected by return_grouped_data().
        $aliases = function (array $fields) use ($reportid, $samplerow): array {
            $resolved = [];
            foreach ($fields as $field) {
                $resolved[] = reporthandler::resolve_field_name($reportid, $field, $samplerow);
            }
            return array_values(array_unique($resolved));
        };
        $groupaliases = $aliases($groupfields);
        $sumaliases = $aliases($sumfields);

        // A field asked to be both grouped and summed is contradictory; the
        // ungrouped path handles it the way it always has.
        if (array_intersect($groupaliases, $sumaliases)) {
            return null;
        }

        return $this->with_constraints($reportid, $constraints,
            static fn(reporthandler $handler): ?array => $handler->return_grouped_data($groupaliases, $sumaliases));
    }

    /**
     * Resolve a logical field name to the report's row key.
     *
     * @param int|string $datasetid Report id.
     * @param string $field Logical field name.
     * @param array $firstrow A sample row.
     * @return string
     */
    #[\Override]
    public function resolve_field(int|string $datasetid, string $field, array $firstrow): string {
        return reporthandler::resolve_field_name((int)$datasetid, $field, $firstrow);
    }

    /**
     * The report's name, formatted for output.
     *
     * @param int|string $datasetid Report id.
     * @return string
     */
    #[\Override]
    public function get_dataset_label(int|string $datasetid): string {
        $report = manager::get_report_from_id((int)$datasetid);
        return format_string($report->get_report_persistent()->get('name'));
    }

    /**
     * The report ids referenced by the given params.
     *
     * @param array $params
     * @return int[]
     */
    private function report_ids(array $params): array {
        $ids = [];
        foreach (['idbase', 'idtotal', 'report'] as $key) {
            if (!empty($params[$key])) {
                $ids[(int)$params[$key]] = (int)$params[$key];
            }
        }
        foreach (shaper::parse_id_list((string)($params['reports'] ?? '')) as $id) {
            $ids[$id] = $id;
        }
        if (count($ids) > self::MAX_REPORTS) {
            throw new \moodle_exception('error:invalidreportid', 'local_wb_dashboard');
        }
        return array_values($ids);
    }

    /**
     * Translate constraints into the report's filter-form value array.
     *
     * Public because the filter-aware download endpoint reuses the exact same
     * mapping to export a report with the page filters applied.
     *
     * @param \core_reportbuilder\datasource $report
     * @param filter_constraint[] $constraints
     * @return array
     */
    public function build_filter_values($report, array $constraints): array {
        if (empty($constraints)) {
            return [];
        }

        // Index the report's active filters by every alias they answer to
        // (full identifier, short name, custom/profile field shortname).
        $byidentifier = [];
        foreach ($report->get_active_filters() as $filter) {
            foreach (self::filter_aliases($filter->get_unique_identifier()) as $alias) {
                $byidentifier[strtolower($alias)] = $filter;
            }
        }

        $values = [];
        foreach ($constraints as $constraint) {
            $filter = $byidentifier[strtolower($constraint->key)] ?? null;
            if ($filter === null) {
                if ($constraint->locked) {
                    // A server-forced restriction this report cannot apply must
                    // never degrade to unfiltered data: fail closed.
                    throw new \moodle_exception(
                        'error:lockedfilternotsupported',
                        'local_wb_dashboard',
                        '',
                        s($constraint->key)
                    );
                }
                continue; // This report does not map that key: ignore it.
            }
            $values += $this->constraint_to_filter_values($filter, $constraint);
        }
        return $values;
    }

    /**
     * Build the filter-form values for one constraint, branching on filter type.
     *
     * @param \core_reportbuilder\local\report\filter $filter
     * @param filter_constraint $constraint
     * @return array
     */
    private function constraint_to_filter_values($filter, filter_constraint $constraint): array {
        $name = $filter->get_unique_identifier();
        $class = $filter->get_filter_class();
        $value = $constraint->value;

        if (is_a($class, select::class, true)) {
            // Core's select filter silently applies NO filter when the value is
            // not a valid option. For a locked (server-forced) constraint that
            // would fail open, so a mismatch must abort instead.
            if ($constraint->locked && !$this->is_valid_select_option($filter, (string)$value)) {
                throw new \moodle_exception('error:lockedfilterinvalidvalue', 'local_wb_dashboard', '', s($constraint->key));
            }
            return [
                "{$name}_operator" => select::EQUAL_TO,
                "{$name}_value" => $value,
            ];
        }

        if (is_a($class, text::class, true)) {
            // Text comparisons are applied verbatim, no option check needed.
            $operator = $constraint->operator === filter_constraint::OP_EQUAL ? text::IS_EQUAL_TO : text::CONTAINS;
            return [
                "{$name}_operator" => $operator,
                "{$name}_value" => (string)$value,
            ];
        }

        if (is_a($class, number::class, true)) {
            switch ($constraint->operator) {
                case filter_constraint::OP_GREATER_EQUAL:
                    return ["{$name}_operator" => number::EQUAL_OR_GREATER_THAN, "{$name}_value1" => (float)$value];
                case filter_constraint::OP_LESS_EQUAL:
                    return ["{$name}_operator" => number::EQUAL_OR_LESS_THAN, "{$name}_value1" => (float)$value];
                case filter_constraint::OP_BETWEEN:
                    [$min, $max] = is_array($value) ? array_values($value) : [$value, $value];
                    return [
                        "{$name}_operator" => number::RANGE,
                        "{$name}_value1" => (float)$min,
                        "{$name}_value2" => (float)$max,
                    ];
                default:
                    return ["{$name}_operator" => number::EQUAL_TO, "{$name}_value1" => (float)$value];
            }
        }

        if (is_a($class, date::class, true)) {
            [$from, $to] = is_array($value) ? array_values($value) : [$value, 0];
            return [
                "{$name}_operator" => date::DATE_RANGE,
                "{$name}_from" => (int)$from,
                "{$name}_to" => (int)$to,
            ];
        }

        return [];
    }

    /**
     * Whether the value is one of the select filter's declared options.
     *
     * @param \core_reportbuilder\local\report\filter $filter
     * @param string $value
     * @return bool
     */
    private function is_valid_select_option($filter, string $value): bool {
        $options = (array)$filter->get_options();
        if (count($options) !== count($options, COUNT_RECURSIVE)) {
            $options = array_merge(...array_values($options));
        }
        return array_key_exists($value, $options);
    }
}
