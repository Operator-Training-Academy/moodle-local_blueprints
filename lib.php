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
 * Library functions for the local_blueprints plugin.
 *
 * @package   local_blueprints
 * @copyright 2026, Operator Training Academy <otancoic@operatortraining.academy>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

function local_blueprints_root_category_id(): int {
    return (int)get_config('local_blueprints', 'rootcategoryid');
}

function local_blueprints_root_category(): ?core_course_category {
    $rootid = local_blueprints_root_category_id();
    if (!$rootid) {
        return null;
    }

    try {
        return core_course_category::get($rootid, IGNORE_MISSING, true);
    } catch (moodle_exception $e) {
        return null;
    }
}

function local_blueprints_category_ids(int $rootid): array {
    global $DB;

    $like = $DB->sql_like('path', ':path', false);
    $records = $DB->get_records_select(
        'course_categories',
        'id = :rootid OR ' . $like,
        ['rootid' => $rootid, 'path' => '%/' . $rootid . '/%'],
        'sortorder ASC',
        'id, name, parent, depth, path'
    );

    return array_map('intval', array_keys($records));
}

function local_blueprints_categories(int $rootid): array {
    global $DB;

    $like = $DB->sql_like('path', ':path', false);
    return $DB->get_records_select(
        'course_categories',
        'id = :rootid OR ' . $like,
        ['rootid' => $rootid, 'path' => '%/' . $rootid . '/%'],
        'sortorder ASC',
        'id, name, parent, depth, path'
    );
}

function local_blueprints_get_blueprints(int $rootid, int $categoryid = 0, string $search = ''): array {
    global $DB;

    $categoryids = $categoryid ? [$categoryid] : local_blueprints_category_ids($rootid);
    if (!$categoryids) {
        return [];
    }

    [$insql, $params] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cat');
    $where = 'c.id <> :siteid AND c.category ' . $insql;
    $params['siteid'] = SITEID;

    if ($search !== '') {
        $searchwhere = [];
        $searchparams = [];
        foreach (['fullname', 'shortname', 'idnumber'] as $field) {
            $param = 'search' . $field;
            $searchwhere[] = $DB->sql_like('c.' . $field, ':' . $param, false, false);
            $searchparams[$param] = '%' . $DB->sql_like_escape($search) . '%';
        }
        $where .= ' AND (' . implode(' OR ', $searchwhere) . ')';
        $params += $searchparams;
    }

    return $DB->get_records_sql(
        "SELECT c.id, c.fullname, c.shortname, c.category, c.summary, cc.name AS categoryname
           FROM {course} c
           JOIN {course_categories} cc ON cc.id = c.category
          WHERE $where
       ORDER BY cc.sortorder ASC, c.sortorder ASC, c.fullname ASC",
        $params
    );
}

function local_blueprints_destination_categories(): array {
    $categories = core_course_category::make_categories_list('local/blueprints:createfromblueprint');
    return $categories ?: [];
}

function local_blueprints_course_image_url(int $courseid): ?moodle_url {
    global $CFG;

    $course = new core_course_list_element(get_course($courseid));

    foreach ($course->get_course_overviewfiles() as $file) {
        if (!$file->is_valid_image()) {
            continue;
        }

        return moodle_url::make_file_url(
            "$CFG->wwwroot/pluginfile.php",
            '/' . $file->get_contextid() . '/' . $file->get_component() . '/' .
                $file->get_filearea() . $file->get_filepath() . $file->get_filename(),
            false
        );
    }

    return null;
}

function local_blueprints_disable_user_data_settings($plan): void {
    if (!method_exists($plan, 'get_settings')) {
        return;
    }

    $userdata = [
        'anonymize',
        'badges',
        'calendars',
        'comments',
        'grade_histories',
        'logs',
        'permissions',
        'role_assignments',
        'roles',
        'users',
        'userscompletion',
    ];

    foreach ($plan->get_settings() as $setting) {
        if (!method_exists($setting, 'get_name') || !method_exists($setting, 'set_value')) {
            continue;
        }

        $name = $setting->get_name();
        $isuserinfo = substr($name, -9) === '_userinfo';
        $isroledata = strpos($name, 'role') !== false || strpos($name, 'permission') !== false;
        if (!in_array($name, $userdata, true) && !$isuserinfo && !$isroledata) {
            continue;
        }

        if (method_exists($setting, 'get_status') && $setting->get_status() !== base_setting::NOT_LOCKED) {
            continue;
        }

        $setting->set_value(false);
    }
}

function local_blueprints_restore_enrolment_methods($plan): void {
    if (!method_exists($plan, 'get_settings')) {
        return;
    }

    foreach ($plan->get_settings() as $setting) {
        if (!method_exists($setting, 'get_name') || !method_exists($setting, 'set_value') ||
                $setting->get_name() !== 'enrolments') {
            continue;
        }

        if (method_exists($setting, 'get_status') && $setting->get_status() !== base_setting::NOT_LOCKED) {
            return;
        }

        $setting->set_value(backup::ENROL_ALWAYS);
        return;
    }
}

/** Keep quizzes in the clone, but leave Moodle 5 question banks in the blueprint. */
function local_blueprints_share_question_banks(base_plan $plan): void {
    $activities = $plan->get_setting('activities');
    if ($activities->get_status() === base_setting::NOT_LOCKED) {
        $activities->set_value(true);
    }
    foreach ($plan->get_settings() as $setting) {
        if (preg_match('/^qbank_\d+_included$/', $setting->get_name()) &&
                $setting->get_status() === base_setting::NOT_LOCKED) {
            $setting->set_value(false);
        }
    }
}

/** Index quiz references by course module and slot number, which survives a full quiz restore. */
function local_blueprints_quiz_references(int $courseid): array {
    global $DB;

    $rows = $DB->get_records_sql(
        "SELECT s.id, cm.id AS cmid, s.slot, r.id AS fixedid, r.questionbankentryid, r.version,
                cat.contextid AS fixedcontext, sr.id AS randomid, sr.questionscontextid, sr.filtercondition
           FROM {course_modules} cm
           JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
           JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :level
           JOIN {quiz_slots} s ON s.quizid = cm.instance
      LEFT JOIN {question_references} r ON r.itemid = s.id AND r.usingcontextid = ctx.id
                AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
      LEFT JOIN {question_bank_entries} e ON e.id = r.questionbankentryid
      LEFT JOIN {question_categories} cat ON cat.id = e.questioncategoryid
      LEFT JOIN {question_set_references} sr ON sr.itemid = s.id AND sr.usingcontextid = ctx.id
                AND sr.component = 'mod_quiz' AND sr.questionarea = 'slot'
          WHERE cm.course = :course AND cm.deletioninprogress = 0",
        ['level' => CONTEXT_MODULE, 'course' => $courseid]
    );
    $refs = [];
    foreach ($rows as $row) {
        $refs[$row->cmid][$row->slot] = $row;
    }
    return $refs;
}

/** Restore exact master-bank selections while retaining the new quiz's own slots and usage context. */
function local_blueprints_preserve_quiz_banks(int $blueprintid, int $courseid, restore_plan $plan): void {
    global $DB;

    $banks = $DB->get_fieldset_sql(
        "SELECT ctx.id
           FROM {course_modules} cm
           JOIN {modules} m ON m.id = cm.module AND m.name = 'qbank'
           JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :level
          WHERE cm.course = :course AND cm.deletioninprogress = 0",
        ['level' => CONTEXT_MODULE, 'course' => $blueprintid]
    );
    if (!$banks) {
        return;
    }
    $banks = array_flip($banks);
    $quizmap = [];
    foreach ($plan->get_tasks() as $task) {
        if ($task instanceof restore_activity_task && $task->get_modulename() === 'quiz') {
            $quizmap[$task->get_old_moduleid()] = $task->get_moduleid();
        }
    }

    $copies = local_blueprints_quiz_references($courseid);
    foreach (local_blueprints_quiz_references($blueprintid) as $cmid => $slots) {
        foreach ($slots as $slot => $source) {
            if (isset($banks[$source->questionscontextid])) {
                $table = 'question_set_references';
                $idfield = 'randomid';
                $fields = ['questionscontextid', 'filtercondition'];
            } else if (isset($banks[$source->fixedcontext])) {
                $table = 'question_references';
                $idfield = 'fixedid';
                $fields = ['questionbankentryid', 'version'];
            } else {
                // Private quiz questions and external banks follow Moodle's normal restore rules.
                continue;
            }

            $copy = $copies[$quizmap[$cmid] ?? 0][$slot] ?? null;
            if (empty($copy->$idfield)) {
                throw new moodle_exception('bankreferencefailed', 'local_blueprints', '', $slot);
            }
            $expected = ['id' => $copy->$idfield];
            $changed = false;
            foreach ($fields as $field) {
                $expected[$field] = $source->$field;
                $changed = $changed || $copy->$field !== $source->$field;
            }
            if ($changed) {
                $DB->update_record($table, (object)$expected);
                $actual = $DB->get_record($table, ['id' => $expected['id']], implode(',', array_keys($expected)));
                if (!$actual || (array)$actual !== $expected) {
                    throw new moodle_exception('bankreferencefailed', 'local_blueprints', '', $slot);
                }
            }
        }
    }
}

function local_blueprints_restore_precheck_message(array $results): string {
    $messages = [];

    foreach (['errors', 'warnings'] as $type) {
        if (empty($results[$type])) {
            continue;
        }

        foreach ((array)$results[$type] as $result) {
            if (is_scalar($result)) {
                $message = (string)$result;
            } else {
                $message = json_encode($result);
                if ($message === false) {
                    $message = print_r($result, true);
                }
            }

            $message = trim(strip_tags($message));
            if ($message === '') {
                continue;
            }

            $messages[] = ucfirst(rtrim($type, 's')) . ': ' . $message;
        }
    }

    return implode(' ', $messages);
}

function local_blueprints_restore_precheck_has_errors(array $results): bool {
    if (empty($results['errors'])) {
        return false;
    }

    foreach ((array)$results['errors'] as $error) {
        if (is_scalar($error) && trim((string)$error) === '') {
            continue;
        }

        return true;
    }

    return false;
}

function local_blueprints_clone_course(
    int $blueprintid,
    string $fullname,
    string $shortname,
    int $categoryid,
    int $startdate = 0,
    ?int $actorid = null,
    bool $regeneratequizpasswords = false
): int {
    global $CFG, $USER;

    require_once($CFG->dirroot . '/course/lib.php');
    require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
    require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

    $actorid = $actorid ?? (int)$USER->id;
    $root = local_blueprints_root_category();
    if (!$root) {
        throw new moodle_exception('missingrootcategory', 'local_blueprints');
    }

    $blueprint = get_course($blueprintid);
    if (!in_array((int)$blueprint->category, local_blueprints_category_ids($root->id), true)) {
        throw new moodle_exception('invalidcourseid');
    }

    require_capability(
        'local/blueprints:createfromblueprint',
        context_coursecat::instance($root->id),
        $actorid
    );

    $destinationcontext = context_coursecat::instance($categoryid);
    require_capability('local/blueprints:createfromblueprint', $destinationcontext, $actorid);

    $admin = get_admin();
    $privilegeduserid = (int)$admin->id;
    $newcourseid = restore_dbops::create_new_course($fullname, $shortname, $categoryid);
    $backupfile = null;

    try {
        $backup = new backup_controller(
            backup::TYPE_1COURSE,
            $blueprintid,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_SAMESITE,
            $privilegeduserid
        );
        $backupid = $backup->get_backupid();
        $backupbasepath = $backup->get_plan()->get_basepath();
        local_blueprints_disable_user_data_settings($backup->get_plan());
        local_blueprints_share_question_banks($backup->get_plan());
        $backup->execute_plan();
        $backupresults = $backup->get_results();
        $backupfile = $backupresults['backup_destination'];
        $backup->destroy();

        if (!file_exists($backupbasepath . '/moodle_backup.xml')) {
            $backupfile->extract_to_pathname(
                get_file_packer('application/vnd.moodle.backup'),
                $backupbasepath
            );
        }

        $restore = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_SAMESITE,
            $privilegeduserid,
            backup::TARGET_NEW_COURSE
        );
        local_blueprints_disable_user_data_settings($restore->get_plan());
        local_blueprints_share_question_banks($restore->get_plan());
        local_blueprints_restore_enrolment_methods($restore->get_plan());

        $precheck = $restore->execute_precheck();
        if (!$precheck) {
            $results = $restore->get_precheck_results();
            $details = local_blueprints_restore_precheck_message($results);
            debugging(
                'local_blueprints restore precheck returned warnings/errors: ' . ($details ?: json_encode($results)),
                DEBUG_DEVELOPER
            );
            if (local_blueprints_restore_precheck_has_errors($results)) {
                $restore->destroy();
                throw new moodle_exception('restoreprecheckfailed', 'local_blueprints', '', $details);
            }
        }

        try {
            $restore->execute_plan();
            local_blueprints_preserve_quiz_banks($blueprintid, $newcourseid, $restore->get_plan());
        } finally {
            $restore->destroy();
        }
        if ($regeneratequizpasswords) {
            local_blueprints_replace_quiz_passwords($newcourseid);
        }
        $backupfile->delete();
        $backupfile = null;

        update_course((object)[
            'id' => $newcourseid,
            'fullname' => $fullname,
            'shortname' => $shortname,
            'startdate' => $startdate,
            'visible' => $CFG->coursevisible ?? 1,
        ]);
    } catch (Throwable $e) {
        if ($backupfile) {
            $backupfile->delete();
        }
        delete_course($newcourseid, false);
        throw $e;
    }

    rebuild_course_cache($newcourseid, true);

    \local_blueprints\event\course_created_from_blueprint::create([
        'context' => context_course::instance($newcourseid),
        'objectid' => $newcourseid,
        'userid' => $actorid,
        'other' => [
            'blueprintid' => $blueprintid,
            'categoryid' => $categoryid,
            'privilegeduserid' => $privilegeduserid,
        ],
    ])->trigger();

    return $newcourseid;
}

/**
 * Generates a quiz password using the configured character policy.
 *
 * @return string
 */
function local_blueprints_generate_quiz_password(): string {
    $avoidambiguous = get_config('local_blueprints', 'quizpasswordavoidambiguous');
    $avoidambiguous = $avoidambiguous === false || (bool)$avoidambiguous;
    $uppercase = get_config('local_blueprints', 'quizpassworduppercase');
    $lowercase = get_config('local_blueprints', 'quizpasswordlowercase');
    $numbers = get_config('local_blueprints', 'quizpasswordnumbers');
    $symbols = get_config('local_blueprints', 'quizpasswordsymbols');
    $characterclasses = [];

    if ($uppercase === false || $uppercase) {
        $characterclasses[] = $avoidambiguous ? 'ABCDEFGHJKLMNPQRSTUVWXYZ' : 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    }
    if ($lowercase === false || $lowercase) {
        $characterclasses[] = $avoidambiguous ? 'abcdefghijkmnpqrstuvwxyz' : 'abcdefghijklmnopqrstuvwxyz';
    }
    if ($numbers === false || $numbers) {
        $characterclasses[] = $avoidambiguous ? '23456789' : '0123456789';
    }
    if ($symbols === false || $symbols) {
        $characterclasses[] = '!#$%&*+-=?@^_';
    }

    $length = get_config('local_blueprints', 'quizpasswordlength');
    $length = $length === false ? 12 : (int)$length;
    if (!$characterclasses || $length < count($characterclasses) || $length < 4 || $length > 255) {
        throw new moodle_exception('invalidquizpasswordsettings', 'local_blueprints');
    }

    $password = [];
    foreach ($characterclasses as $characters) {
        $password[] = $characters[random_int(0, strlen($characters) - 1)];
    }

    $characters = implode('', $characterclasses);
    while (count($password) < $length) {
        $password[] = $characters[random_int(0, strlen($characters) - 1)];
    }

    for ($index = count($password) - 1; $index > 0; $index--) {
        $swapindex = random_int(0, $index);
        [$password[$index], $password[$swapindex]] = [$password[$swapindex], $password[$index]];
    }

    return implode('', $password);
}

/**
 * Replaces all default and override passwords for quizzes in a course.
 *
 * @param int $courseid Course ID.
 */
function local_blueprints_replace_quiz_passwords(int $courseid): void {
    global $DB;

    $dbman = $DB->get_manager();
    if (!$dbman->table_exists(new xmldb_table('quiz'))) {
        return;
    }

    $quizids = $DB->get_fieldset_select('quiz', 'id', 'course = :courseid', ['courseid' => $courseid]);
    foreach ($quizids as $quizid) {
        $DB->set_field('quiz', 'password', local_blueprints_generate_quiz_password(), ['id' => $quizid]);
    }

    if (!$dbman->table_exists(new xmldb_table('quiz_overrides'))) {
        return;
    }

    $overridesql = 'SELECT qo.id
                      FROM {quiz_overrides} qo
                      JOIN {quiz} q ON q.id = qo.quiz
                     WHERE q.course = :courseid';
    $overrideids = $DB->get_fieldset_sql($overridesql, ['courseid' => $courseid]);
    foreach ($overrideids as $overrideid) {
        $DB->set_field('quiz_overrides', 'password', local_blueprints_generate_quiz_password(), ['id' => $overrideid]);
    }
}

function local_blueprints_enqueue_launch_button(): void {
    global $PAGE;

    if (!get_config('local_blueprints', 'showbutton')) {
        return;
    }

    if (!isloggedin() || isguestuser()) {
        return;
    }

    $pagetype = $PAGE->pagetype ?? '';
    $pagepath = $PAGE->url->get_path(false);
    if (!in_array($pagetype, ['course-index-category', 'course-management', 'my-index', 'my-courses'], true)
            && $pagepath !== '/my/courses.php') {
        return;
    }

    $root = local_blueprints_root_category();
    if (!$root) {
        return;
    }

    $context = context_coursecat::instance($root->id);
    if (!has_capability('local/blueprints:createfromblueprint', $context)) {
        return;
    }

    $url = new moodle_url('/local/blueprints/index.php');
    $label = get_string('blueprints', 'local_blueprints');
    $button = html_writer::link($url, $label, [
        'class' => 'btn btn-primary local-blueprints-launch',
        'data-local-blueprints-launch' => '1',
    ]);
    $button = html_writer::div($button, 'singlebutton local-blueprints-singlebutton');

    $jsbutton = json_encode($button);
    $js = "
        (function() {
            var button = $jsbutton;
            if (document.querySelector('[data-local-blueprints-launch]')) {
                return;
            }
            var createForm = document.querySelector('form[action*=\"/course/edit.php\"]');
            if (createForm) {
                var createButton = createForm.closest('.singlebutton') || createForm;
                createButton.insertAdjacentHTML('afterend', button);
                return;
            }

            var target = document.querySelector([
                '#action_bar',
                '[data-region=\"header-actions-container\"]',
                '.coursecat-management-buttons',
                '.page-header-actions',
                '.buttons'
            ].join(', '));
            if (target) {
                target.insertAdjacentHTML('beforeend', button);
            }
        }());
    ";

    $PAGE->requires->js_init_code($js);
}
