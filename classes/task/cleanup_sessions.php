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

namespace mod_missingphrase\task;

use mod_missingphrase\local\session;

/**
 * Close sessions left in progress for too long (and drop their drafts).
 *
 * A session untouched for the number of days in the setting mod_missingphrase/sessionexpirydays (0 = never) is marked
 * abandoned: it keeps its submitted answers for the reports, is never graded and never counts for completion. Import
 * staging files live in the user's draft area, which core already purges after four days
 * (file_storage::cron(), "Deleting old draft files").
 *
 * @package    mod_missingphrase
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_sessions extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskcleanupsessions', 'mod_missingphrase');
    }

    /**
     * Run the task.
     *
     * @return void
     */
    public function execute(): void {
        $days = (int) get_config('mod_missingphrase', 'sessionexpirydays');
        if ($days <= 0) {
            mtrace('mod_missingphrase: session expiry is off.');
            return;
        }
        $count = session::abandon_stale(time() - $days * DAYSECS);
        mtrace("mod_missingphrase: {$count} session(s) left in progress for more than {$days} day(s) marked abandoned.");
    }
}
