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

namespace local_wb_dashboard\local\security;

use moodle_exception;

/**
 * Signs the server-rendered definition of a dashboard widget.
 *
 * A shortcode decides which report a widget reads, with which parameters and
 * which fixed filters. That definition travels through the browser and comes
 * back with every data request, so without protection a caller could change
 * it — pick another report or field, or drop the fixed filters. The shortcode
 * therefore signs the definition (HMAC-SHA256 with a site secret) and every
 * web service recomputes the signature over what it received and refuses a
 * mismatch.
 *
 * What the signature does NOT say is who wrote the shortcode: any definition
 * rendered by the shortcodes filter gets signed. Access to the report's data
 * is still decided per request by {@see \local_wb_dashboard\local\access\report_access}.
 *
 * @package    local_wb_dashboard
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class definition_signer {
    /**
     * Signature of a data widget (chart, digits, toplist) definition.
     *
     * @param string $source Source name.
     * @param array $sourceparams WS name/value pair list.
     * @param array $fixedfilters List of {key, type, value} fixed filter values.
     * @return string
     */
    public static function sign_data(string $source, array $sourceparams, array $fixedfilters): string {
        $fixed = [];
        foreach ($fixedfilters as $filter) {
            $fixed[] = [(string)($filter['key'] ?? ''), (string)($filter['type'] ?? ''), (string)($filter['value'] ?? '')];
        }
        return self::sign(['data', $source, self::normalize_params($sourceparams), $fixed]);
    }

    /**
     * Signature of a dynamic filter-options lookup.
     *
     * @param string $source Source name.
     * @param array $sourceparams WS name/value pair list.
     * @param string $field Field the option values come from.
     * @param string $groupfield Field grouping the options ('' for a flat lookup).
     * @return string
     */
    public static function sign_options(string $source, array $sourceparams, string $field, string $groupfield): string {
        return self::sign(['options', $source, self::normalize_params($sourceparams), $field, $groupfield]);
    }

    /**
     * Signature of a report download link.
     *
     * @param int $reportid
     * @return string
     */
    public static function sign_download(int $reportid): string {
        return self::sign(['download', $reportid]);
    }

    /**
     * Refuse a request whose definition does not carry the expected signature.
     *
     * @param string $expected The signature computed over the received definition.
     * @param string $given The signature the client sent.
     * @throws moodle_exception
     */
    public static function require_valid(string $expected, string $given): void {
        if ($given === '' || !hash_equals($expected, $given)) {
            throw new moodle_exception('error:invalidsignature', 'local_wb_dashboard');
        }
    }

    /**
     * Name/value pairs as a name => value map in a stable order (the last
     * value of a repeated name wins, as in pipeline::allowlist_params()).
     *
     * @param array $sourceparams WS name/value pair list.
     * @return array<string, string>
     */
    private static function normalize_params(array $sourceparams): array {
        $params = [];
        foreach ($sourceparams as $pair) {
            $params[(string)($pair['name'] ?? '')] = (string)($pair['value'] ?? '');
        }
        ksort($params, SORT_STRING);
        return $params;
    }

    /**
     * HMAC over the canonical JSON form of the given parts.
     *
     * @param array $parts
     * @return string
     */
    private static function sign(array $parts): string {
        $payload = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new moodle_exception('error:invalidsignature', 'local_wb_dashboard');
        }
        return hash_hmac('sha256', $payload, self::key());
    }

    /**
     * The site's signing secret, created on first use.
     *
     * @return string
     */
    private static function key(): string {
        $key = get_config('local_wb_dashboard', 'signingkey');
        if (!is_string($key) || strlen($key) < 64) {
            $key = bin2hex(random_bytes(32));
            set_config('signingkey', $key, 'local_wb_dashboard');
        }
        return $key;
    }
}
