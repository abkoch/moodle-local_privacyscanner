<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_privacyscanner;

/**
 * Acknowledgement of the notice on the nature of the results, required once per user before first use.
 *
 * The acknowledgement is stored as user preference "local_privacyscanner_acknowledged" with the version of the notice and the time
 * ("<version>:<timestamp>"). If the wording of the notice changes substantially, VERSION is increased and every user has
 * to acknowledge the new notice.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class acknowledgement {
    /** @var int Version of the notice. */
    public const VERSION = 2;

    /** @var string Name of the user preference. */
    public const PREFERENCE = 'local_privacyscanner_acknowledged';

    /**
     * Time of the acknowledgement of the current notice by a user, or 0.
     *
     * @param int|null $userid Default: current user.
     * @return int
     */
    public static function time(?int $userid = null): int {
        $value = (string)get_user_preferences(self::PREFERENCE, '', $userid);
        $parts = explode(':', $value);
        if (count($parts) !== 2 || (int)$parts[0] !== self::VERSION) {
            return 0;
        }
        return (int)$parts[1];
    }

    /**
     * Has the current user acknowledged the current notice?
     *
     * @return bool
     */
    public static function is_acknowledged(): bool {
        return self::time() > 0;
    }

    /**
     * Store the acknowledgement of the current user.
     */
    public static function acknowledge(): void {
        set_user_preference(self::PREFERENCE, self::VERSION . ':' . time());
    }

    /**
     * Redirect to the notice if the current user has not acknowledged it yet.
     *
     * @param \moodle_url $returnurl Page to return to after the acknowledgement.
     */
    public static function require_acknowledged(\moodle_url $returnurl): void {
        if (self::is_acknowledged()) {
            return;
        }
        redirect(new \moodle_url('/local/privacyscanner/acknowledge.php', ['returnurl' => $returnurl->out_as_local_url(false)]));
    }
}
