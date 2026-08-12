<?php
session_start();
require_once 'db.php';

// Enable PDO error exceptions for easier debugging
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// 1. LOGIN CHECK
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// Guard against a stale session: if the database was reset/re-imported
// (e.g. a fresh copy of projecttasks.sql) after this browser last logged
// in, $_SESSION['user_id'] can still point at a user_id that no longer
// exists. Every INSERT below (projects, tasks, comments) has a foreign
// key back to users.id, so that combination used to fail with an uncaught
// "Integrity constraint violation ... FOREIGN KEY (user_id) REFERENCES
// users (id)" instead of just sending the person back to log in again.
$stmtUserCheck = $pdo->prepare("SELECT id FROM users WHERE id = ?");
$stmtUserCheck->execute([$user_id]);
if (!$stmtUserCheck->fetchColumn()) {
    session_unset();
    session_destroy();
    header("Location: login.php");
    exit;
}

$view = $_GET['view'] ?? 'today';
$active_project_id = !empty($_GET['project']) ? (int)$_GET['project'] : null;
$active_task_id = !empty($_GET['task']) ? (int)$_GET['task'] : null;

// Turns a PHP upload error code into a message people can actually act on.
// UPLOAD_ERR_INI_SIZE/FORM_SIZE (by far the most common one - "large size
// files are not uploaded") previously failed completely silently: the task
// still saved, the attachment just vanished with no explanation anywhere.
function describeUploadError($errorCode) {
    $maxUploadBytes = min(
        parseIniSizeToBytes(ini_get('upload_max_filesize')),
        parseIniSizeToBytes(ini_get('post_max_size'))
    );
    $maxUploadLabel = $maxUploadBytes > 0 ? formatBytes($maxUploadBytes) : 'the server limit';

    switch ($errorCode) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return "That attachment is too large (server limit is currently {$maxUploadLabel}). The task was saved without it - try a smaller file, or ask whoever manages the server to raise upload_max_filesize / post_max_size.";
        case UPLOAD_ERR_PARTIAL:
            return "The attachment only partially uploaded (likely a dropped connection). The task was saved without it - please try again.";
        default:
            return "Something went wrong uploading that attachment. The task was saved without it.";
    }
}

function parseIniSizeToBytes($val) {
    $val = trim((string)$val);
    if ($val === '' || $val === '0') return 0;
    $unit = strtolower(substr($val, -1));
    $num = (float)$val;
    switch ($unit) {
        case 'g': return (int)($num * 1024 * 1024 * 1024);
        case 'm': return (int)($num * 1024 * 1024);
        case 'k': return (int)($num * 1024);
        default: return (int)$num;
    }
}

function formatBytes($bytes) {
    if ($bytes >= 1024 * 1024 * 1024) return round($bytes / (1024 * 1024 * 1024), 1) . 'GB';
    if ($bytes >= 1024 * 1024) return round($bytes / (1024 * 1024), 1) . 'MB';
    if ($bytes >= 1024) return round($bytes / 1024, 1) . 'KB';
    return $bytes . 'B';
}

// When an upload exceeds post_max_size, PHP empties $_POST and $_FILES
// entirely before this script ever runs - so none of the action handlers
// below even see the request, and it looked like nothing happened at all.
// Catch that specific case here and bounce back with a clear message
// instead of silently doing nothing.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    empty($_POST) && empty($_FILES) &&
    !empty($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 0
) {
    $_SESSION['attachment_error'] = describeUploadError(UPLOAD_ERR_FORM_SIZE);
    $backProjectId = !empty($_GET['project']) ? (int)$_GET['project'] : '';
    header('Location: index.php' . ($backProjectId ? '?project=' . $backProjectId : ''));
    exit;
}

// 2. FETCH USER DETAILS
$stmtUser = $pdo->prepare("SELECT name, email FROM users WHERE id = ?");
$stmtUser->execute([$user_id]);
$currentUser = $stmtUser->fetch(PDO::FETCH_ASSOC);

$userName = $currentUser['name'] ?? $_SESSION['user_name'] ?? 'User';
$userInitial = strtoupper(substr($userName, 0, 1));

// HELPER: Ensures a valid project_id exists in database to prevent Foreign Key errors
function getValidProjectId($pdo, $user_id, $requested_project_id = null) {
    if ($requested_project_id) {
        $chk = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND user_id = ?");
        $chk->execute([$requested_project_id, $user_id]);
        $found = $chk->fetchColumn();
        if ($found) return (int)$found;
    }

    $fallbackStmt = $pdo->prepare("SELECT id FROM projects WHERE user_id = ? ORDER BY id ASC LIMIT 1");
    $fallbackStmt->execute([$user_id]);
    $existingId = $fallbackStmt->fetchColumn();

    if ($existingId) {
        return (int)$existingId;
    }

    // Auto-create default 'Inbox' project if user has zero projects
    $createStmt = $pdo->prepare("INSERT INTO projects (user_id, name) VALUES (?, 'Inbox')");
    $createStmt->execute([$user_id]);
    return (int)$pdo->lastInsertId();
}

// HELPER: turns a task's raw due_date ("2026-08-06") into the same
// Today/Tomorrow/Yesterday/weekday wording the date-picker chips use,
// so the task row can show the actual due date instead of the literal
// word "Today" for every task regardless of what was picked.
function formatDueDateLabel($dueDateStr) {
    if (empty($dueDateStr) || $dueDateStr === '0000-00-00') {
        return ['label' => '', 'overdue' => false];
    }
    $dueTs = strtotime($dueDateStr);
    if ($dueTs === false) {
        return ['label' => '', 'overdue' => false];
    }

    $todayTs = strtotime(date('Y-m-d'));
    $dueDayTs = strtotime(date('Y-m-d', $dueTs));
    $dayDiff = (int)round(($dueDayTs - $todayTs) / 86400);

    if ($dayDiff === 0) {
        $label = 'Today';
    } elseif ($dayDiff === 1) {
        $label = 'Tomorrow';
    } elseif ($dayDiff === -1) {
        $label = 'Yesterday';
    } elseif ($dayDiff > 1 && $dayDiff < 7) {
        $label = date('D', $dueTs);
    } else {
        $label = date('M j', $dueTs);
    }

    return ['label' => $label, 'overdue' => $dayDiff < 0];
}

// 3. POST HANDLER: ADD PROJECT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_project') {
    $projectName = trim($_POST['project_name'] ?? '');
    $projectDescription = trim($_POST['project_description'] ?? '');
    $position = $_POST['position'] ?? null; // 'above' | 'below' | null
    $referenceProjectId = !empty($_POST['reference_project_id']) ? (int)$_POST['reference_project_id'] : null;

    if (!empty($projectName)) {
        // Work out where this project should sit in the list. Falls back to
        // "append at the end" if sort_order doesn't exist yet or no
        // above/below reference was given (requires
        // migration_add_project_description_order.sql).
        //
        // IMPORTANT: sort_order support and description support are checked
        // independently now. Previously this whole block (backfill + position
        // math + the 4-column INSERT) shared one try/catch, so if sort_order
        // didn't exist yet, the very first statement threw immediately and
        // jumped straight to the bare 2-column INSERT fallback below - which
        // silently dropped the description the user typed AND ignored
        // "above"/"below" entirely (new projects always landed at the bottom,
        // in plain id order). Splitting the checks means a missing sort_order
        // column no longer takes the description down with it.
        $sortOrderSupported = true;
        try {
            // Existing projects may still have sort_order = NULL (created before
            // this column existed). MySQL sorts NULL before any number in ASC
            // order, so nudging off a NULL reference silently placed new
            // projects at the very bottom instead of next to the clicked one.
            // Backfill NULLs to a real number (based on current id order) first.
            $pdo->prepare("UPDATE projects SET sort_order = id WHERE user_id = ? AND sort_order IS NULL")->execute([$user_id]);
        } catch (PDOException $e) {
            $sortOrderSupported = false;
        }

        $sortOrder = null;
        if ($sortOrderSupported) {
            if ($position && $referenceProjectId) {
                $stmt = $pdo->prepare("SELECT sort_order FROM projects WHERE id = ? AND user_id = ?");
                $stmt->execute([$referenceProjectId, $user_id]);
                $refSortOrder = $stmt->fetchColumn();
                if ($refSortOrder !== false) {
                    // Simple approach: nudge one step above/below the reference
                    // project. Ties are broken by id in the ORDER BY, so this
                    // stays good enough without a full gap-based reordering scheme.
                    $sortOrder = $position === 'above' ? ((int)$refSortOrder - 1) : ((int)$refSortOrder + 1);

                    // If that slot is already taken by another project, make room
                    // by shifting everything from that point in the requested
                    // direction, so repeated "add above" on the same project
                    // doesn't collide/tie with a previous insert.
                    if ($position === 'above') {
                        $pdo->prepare("UPDATE projects SET sort_order = sort_order - 1 WHERE user_id = ? AND sort_order <= ?")->execute([$user_id, $sortOrder]);
                    } else {
                        $pdo->prepare("UPDATE projects SET sort_order = sort_order + 1 WHERE user_id = ? AND sort_order >= ?")->execute([$user_id, $sortOrder]);
                    }
                }
            }
            if ($sortOrder === null) {
                $stmt = $pdo->query("SELECT MAX(sort_order) FROM projects WHERE user_id = " . (int)$user_id);
                $maxSortOrder = $stmt->fetchColumn();
                $sortOrder = ($maxSortOrder !== false && $maxSortOrder !== null) ? ((int)$maxSortOrder + 1) : 0;
            }
        }

        try {
            if ($sortOrderSupported) {
                $stmt = $pdo->prepare("INSERT INTO projects (user_id, name, description, sort_order) VALUES (?, ?, ?, ?)");
                $stmt->execute([$user_id, $projectName, $projectDescription, $sortOrder]);
            } else {
                // sort_order isn't available, but description still is - keep
                // the description instead of dropping it along with ordering.
                $stmt = $pdo->prepare("INSERT INTO projects (user_id, name, description) VALUES (?, ?, ?)");
                $stmt->execute([$user_id, $projectName, $projectDescription]);
            }
        } catch (PDOException $e) {
            // description column doesn't exist yet either - bare insert.
            $stmt = $pdo->prepare("INSERT INTO projects (user_id, name) VALUES (?, ?)");
            $stmt->execute([$user_id, $projectName]);
        }

        $newProjectId = $pdo->lastInsertId();
        header("Location: index.php?project=" . $newProjectId . ($sortOrderSupported ? "" : "&needs_migration=project_description_order"));
        exit;
    }
}

// 3a. POST HANDLER: EDIT PROJECT (name + description, from the "..." menu's Edit modal)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_project') {
    $editProjectId = (int)($_POST['project_id'] ?? 0);
    $newName = trim($_POST['project_name'] ?? '');
    $newDescription = trim($_POST['project_description'] ?? '');

    if ($editProjectId && $newName !== '') {
        try {
            $stmt = $pdo->prepare("UPDATE projects SET name = ?, description = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$newName, $newDescription, $editProjectId, $user_id]);
        } catch (PDOException $e) {
            // description column doesn't exist yet - just update the name
            $stmt = $pdo->prepare("UPDATE projects SET name = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$newName, $editProjectId, $user_id]);
        }
    }

    header("Location: index.php?project=" . $editProjectId);
    exit;
}

// 3c. POST HANDLER: DUPLICATE PROJECT
// Copies the project and its top-level tasks. Note: to keep this manageable,
// sub-task nesting isn't preserved in the duplicate - the copy gets a flat
// list of the same task titles rather than rebuilding the parent/child tree.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'duplicate_project') {
    $sourceProjectId = (int)($_POST['project_id'] ?? 0);

    $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ? AND user_id = ?");
    $stmt->execute([$sourceProjectId, $user_id]);
    $sourceProject = $stmt->fetch(PDO::FETCH_ASSOC);

    $newProjectId = null;
    if ($sourceProject) {
        $stmt = $pdo->prepare("INSERT INTO projects (user_id, name) VALUES (?, ?)");
        $stmt->execute([$user_id, $sourceProject['name'] . ' (copy)']);
        $newProjectId = $pdo->lastInsertId();

        $stmtTasks = $pdo->prepare("SELECT * FROM tasks WHERE user_id = ? AND project_id = ?");
        $stmtTasks->execute([$user_id, $sourceProjectId]);
        $sourceTasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);

        foreach ($sourceTasks as $t) {
            try {
                $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$user_id, $newProjectId, $t['title'], $t['description'] ?? '', $t['due_date'] ?? date('Y-m-d'), $t['priority'] ?? 4, $t['attachment'] ?? null]);
            } catch (PDOException $e) {
                // Skip a task if its columns don't match this DB's schema rather than failing the whole duplicate
            }
        }
    }

    header("Location: index.php?project=" . ($newProjectId ?: $sourceProjectId));
    exit;
}

// 3d. POST HANDLER: ARCHIVE PROJECT (soft-hide from the sidebar)
// Requires migration_add_project_archived.sql. Falls back to a no-op if that
// column doesn't exist yet, rather than crashing.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'archive_project') {
    $archiveProjectId = (int)($_POST['project_id'] ?? 0);
    try {
        $stmt = $pdo->prepare("UPDATE projects SET archived = 1 WHERE id = ? AND user_id = ?");
        $stmt->execute([$archiveProjectId, $user_id]);
    } catch (PDOException $e) {
        // archived column doesn't exist yet - run migration_add_project_archived.sql
    }
    header("Location: index.php");
    exit;
}

// 3e. POST HANDLER: DELETE PROJECT (deletes the project and all its tasks)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_project') {
    $deleteProjectId = (int)($_POST['project_id'] ?? 0);

    $stmt = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND user_id = ?");
    $stmt->execute([$deleteProjectId, $user_id]);
    if ($stmt->fetch()) {
        try {
            $pdo->beginTransaction();

            // Delete sub-tasks (any task with a parent_id) BEFORE their parents.
            // tasks.parent_id self-references tasks.id, so deleting a parent row
            // while a child still points at it can violate that foreign key -
            // which, with PDO::ERRMODE_EXCEPTION on, threw an uncaught exception
            // and made the whole "Delete" button look like it silently did nothing.
            $stmt = $pdo->prepare("DELETE FROM tasks WHERE project_id = ? AND user_id = ? AND parent_id IS NOT NULL");
            $stmt->execute([$deleteProjectId, $user_id]);

            $stmt = $pdo->prepare("DELETE FROM tasks WHERE project_id = ? AND user_id = ?");
            $stmt->execute([$deleteProjectId, $user_id]);

            $stmt = $pdo->prepare("DELETE FROM projects WHERE id = ? AND user_id = ?");
            $stmt->execute([$deleteProjectId, $user_id]);

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            header("Location: index.php?project=" . $deleteProjectId . "&delete_error=1");
            exit;
        }
    }

    header("Location: index.php");
    exit;
}

// 3f. GET HANDLER: EXPORT PROJECT TASKS TO CSV (used by the project "..." menu's Export to CSV option)
if (isset($_GET['export_csv']) && !empty($_GET['project'])) {
    $exportProjectId = (int)$_GET['project'];

    $stmt = $pdo->prepare("SELECT name FROM projects WHERE id = ? AND user_id = ?");
    $stmt->execute([$exportProjectId, $user_id]);
    $exportProjectName = $stmt->fetchColumn();

    if ($exportProjectName) {
        $stmt = $pdo->prepare("SELECT title, description, due_date, priority FROM tasks WHERE project_id = ? AND user_id = ? ORDER BY id ASC");
        $stmt->execute([$exportProjectId, $user_id]);
        $exportTasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $exportProjectName) . '.csv"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Title', 'Description', 'Due Date', 'Priority']);
        foreach ($exportTasks as $t) {
            fputcsv($out, [$t['title'], $t['description'], $t['due_date'], $t['priority']]);
        }
        fclose($out);
        exit;
    }
}

// 4. POST HANDLER: ADD TASK
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_task') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $due_date = !empty($_POST['due_date']) ? $_POST['due_date'] : date('Y-m-d');
    $priority = (int)($_POST['priority'] ?? 4);
    $parent_id = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
    
    // Time Duration - stored as plain total_hours/total_minutes ints now
    // (not an absolute reminder_time timestamp math'd against created_at).
    // That old approach broke whenever the DB server's clock/timezone didn't
    // exactly match PHP's, or migration_add_created_at.sql hadn't been run -
    // storing exactly what was typed sidesteps all of that.
    $raw_reminder = !empty($_POST['reminder_time']) ? trim($_POST['reminder_time']) : null;
    $total_hours = 0;
    $total_minutes = 0;

    if ($raw_reminder !== null && $raw_reminder !== '') {
        if (preg_match('/(\d+)\s*hr/i', $raw_reminder, $m)) {
            $total_hours = (int)$m[1];
        }
        if (preg_match('/(\d+)\s*min/i', $raw_reminder, $m)) {
            $total_minutes = (int)$m[1];
        }
        // Hours are no longer capped - the person can type any number of
        // digits and it's stored as entered. Minutes stay capped at 59
        // since 60+ minutes is just more hours.
        $total_hours = max(0, $total_hours);
        $total_minutes = max(0, min(59, $total_minutes));
    }

    // Resolve guaranteed existing project ID
    $posted_project_id = !empty($_POST['project_id']) ? (int)$_POST['project_id'] : $active_project_id;
    $project_id = getValidProjectId($pdo, $user_id, $posted_project_id);

    // Attachment file handler
    $attachmentPath = null;
    if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = 'uploads/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }

            $fileTmpPath = $_FILES['attachment']['tmp_name'];
            $fileName = basename($_FILES['attachment']['name']);
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            $newFileName = time() . '_' . uniqid() . '.' . $fileExtension;
            $destPath = $uploadDir . $newFileName;

            if (move_uploaded_file($fileTmpPath, $destPath)) {
                $attachmentPath = $destPath;
            }
        } else {
            // Large files (or other upload failures) used to fail silently -
            // the task still saved, but the attachment just vanished with no
            // explanation. Surface a clear message instead via a one-time
            // session flash, shown at the top of the page after the redirect.
            $_SESSION['attachment_error'] = describeUploadError($_FILES['attachment']['error']);
        }
    }

    if (!empty($title)) {
        // Anchor created_at to the exact same PHP clock reading used for
        // reminder_time above, instead of letting the DB fill it in with its
        // own CURRENT_TIMESTAMP default. If the DB server's timezone doesn't
        // match PHP's (a very common setup mismatch), reminder_time and
        // created_at would end up measured from two different clocks -
        // e.g. a task set for "12 hrs" showing up as "9 hrs" once the gap
        // between those two clocks got subtracted in. Both now come from
        // this single date('Y-m-d H:i:s') call, so the duration always
        // comes out exactly as entered no matter how the DB is configured.
        $created_at = date('Y-m-d H:i:s');

        try {
            // Full schema, including parent_id (migration_add_parent_id.sql)
            // and total_hours/total_minutes (migration_add_task_duration.sql)
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, parent_id, title, description, due_date, priority, attachment, total_hours, total_minutes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$user_id, $project_id, $parent_id, $title, $description, $due_date, $priority, $attachmentPath, $total_hours, $total_minutes, $created_at]);
        } catch (PDOException $e) {
            try {
                // Fallback: no parent_id column yet (migration not run) - saves as a normal top-level task
                $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment, total_hours, total_minutes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority, $attachmentPath, $total_hours, $total_minutes, $created_at]);
            } catch (PDOException $e2) {
                try {
                    // Fallback: no total_hours/total_minutes columns yet either (migration_add_task_duration.sql not run)
                    $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority, $attachmentPath, $created_at]);
                } catch (PDOException $e3) {
                    $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority]);
                }
            }
        }
    }

    // If this was a sub-task, send the user back to the parent task's popup
    if ($parent_id) {
        header("Location: index.php?project=" . $project_id . "&task=" . $parent_id);
    } else {
        header("Location: index.php?project=" . $project_id);
    }
    exit;
}

// 4b. POST HANDLER: DELETE TASK (used by the "..." menu in the task popup)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_task') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);

    // Only allow deleting a task that belongs to this user
    $stmt = $pdo->prepare("SELECT attachment FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $taskToDelete = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($taskToDelete) {
        if (!empty($taskToDelete['attachment']) && file_exists($taskToDelete['attachment'])) {
            @unlink($taskToDelete['attachment']);
        }
        $stmt = $pdo->prepare("DELETE FROM tasks WHERE id = ? AND user_id = ?");
        $stmt->execute([$task_id, $user_id]);
        // Note: if migration_add_parent_id.sql has been run, ON DELETE CASCADE
        // automatically removes this task's sub-tasks too.
    }

    header("Location: index.php?project=" . $redirect_project_id);
    exit;
}

// 4d. POST HANDLER: DUPLICATE TASK (used by the "..." menu's Duplicate option)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'duplicate_task') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);

    $stmt = $pdo->prepare("SELECT * FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $original = $stmt->fetch(PDO::FETCH_ASSOC);
    $newTaskId = null;

    if ($original) {
        try {
            // Full schema (parent_id + total_hours/total_minutes)
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, parent_id, title, description, due_date, priority, attachment, total_hours, total_minutes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $user_id,
                $original['project_id'],
                $original['parent_id'] ?? null,
                $original['title'] . ' (copy)',
                $original['description'],
                $original['due_date'],
                $original['priority'],
                $original['attachment'],
                $original['total_hours'] ?? 0,
                $original['total_minutes'] ?? 0,
            ]);
        } catch (PDOException $e) {
            // Fallback for a DB without parent_id/total_hours/total_minutes yet
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $user_id,
                $original['project_id'],
                $original['title'] . ' (copy)',
                $original['description'],
                $original['due_date'],
                $original['priority'],
                $original['attachment'],
            ]);
        }
        $newTaskId = $pdo->lastInsertId();
    }

    if ($newTaskId) {
        header("Location: index.php?project=" . $redirect_project_id . "&task=" . $newTaskId);
    } else {
        header("Location: index.php?project=" . $redirect_project_id);
    }
    exit;
}

// 4c. POST HANDLER: ADD / REPLACE / REMOVE A TASK'S ATTACHMENT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_attachment') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);

    $stmt = $pdo->prepare("SELECT attachment FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $existingTask = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existingTask) {
        if (!empty($_POST['remove_attachment'])) {
            if (!empty($existingTask['attachment']) && file_exists($existingTask['attachment'])) {
                @unlink($existingTask['attachment']);
            }
            $stmt = $pdo->prepare("UPDATE tasks SET attachment = NULL WHERE id = ? AND user_id = ?");
            $stmt->execute([$task_id, $user_id]);
        } elseif (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
                $uploadDir = 'uploads/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                $fileName = basename($_FILES['attachment']['name']);
                $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $newFileName = time() . '_' . uniqid() . '.' . $fileExtension;
                $destPath = $uploadDir . $newFileName;

                if (move_uploaded_file($_FILES['attachment']['tmp_name'], $destPath)) {
                    if (!empty($existingTask['attachment']) && file_exists($existingTask['attachment'])) {
                        @unlink($existingTask['attachment']);
                    }
                    $stmt = $pdo->prepare("UPDATE tasks SET attachment = ? WHERE id = ? AND user_id = ?");
                    $stmt->execute([$destPath, $task_id, $user_id]);
                }
            } else {
                // Same flash-message treatment as the add_task upload above -
                // previously a too-large file here just silently kept the
                // task's old attachment (or none) with no explanation.
                $_SESSION['attachment_error'] = describeUploadError($_FILES['attachment']['error']);
            }
        }
    }

    header("Location: index.php?project=" . $redirect_project_id . "&task=" . $task_id);
    exit;
}

// Saves the reminder set from the task-detail panel. This used to only
// update the on-screen text via JS and never actually reached the server -
// so anything typed there looked right for a moment but was never stored,
// and reverted (or showed stale data) the next time the page loaded.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_reminder') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);

    $stmt = $pdo->prepare("SELECT id FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $existingTask = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existingTask) {
        $raw_reminder = !empty($_POST['reminder_time']) ? trim($_POST['reminder_time']) : null;
        $total_hours = 0;
        $total_minutes = 0;

        if ($raw_reminder !== null && $raw_reminder !== '') {
            if (preg_match('/(\d+)\s*hr/i', $raw_reminder, $m)) {
                $total_hours = (int)$m[1];
            }
            if (preg_match('/(\d+)\s*min/i', $raw_reminder, $m)) {
                $total_minutes = (int)$m[1];
            }
            // Hours are no longer capped - same as the add-task handler above.
            $total_hours = max(0, $total_hours);
            $total_minutes = max(0, min(59, $total_minutes));
        }

        if (!empty($_POST['remove_reminder'])) {
            $stmt = $pdo->prepare("UPDATE tasks SET total_hours = 0, total_minutes = 0 WHERE id = ? AND user_id = ?");
            $stmt->execute([$task_id, $user_id]);
        } else {
            $stmt = $pdo->prepare("UPDATE tasks SET total_hours = ?, total_minutes = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$total_hours, $total_minutes, $task_id, $user_id]);
        }
    }

    header("Location: index.php?project=" . $redirect_project_id . "&task=" . $task_id);
    exit;
}

// Saves the priority chosen from the task-detail panel's P1-P4 select. This
// used to only be a plain <select> with no
// onchange handler and no form around it - so picking a priority updated
// nothing but the dropdown's own visual state and reverted on next load.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_priority') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);
    $new_priority = (int)($_POST['priority'] ?? 4);
    if ($new_priority < 1 || $new_priority > 4) {
        $new_priority = 4;
    }

    $stmt = $pdo->prepare("SELECT id FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    if ($stmt->fetchColumn()) {
        $stmt = $pdo->prepare("UPDATE tasks SET priority = ? WHERE id = ? AND user_id = ?");
        $stmt->execute([$new_priority, $task_id, $user_id]);
    }

    header("Location: index.php?project=" . $redirect_project_id . "&task=" . $task_id);
    exit;
}

// 4f. POST/GET HANDLER (AJAX): TASK COMMENTS - list / add / edit / delete
// Comments used to be client-side only (a JS object that reset on every
// page reload - see commentsStore in the script below). These persist them
// to task_comments (migration_add_task_comments.sql) instead. Responds with
// JSON rather than redirecting, since the modal stays open while this runs.
if (isset($_REQUEST['action']) && in_array($_REQUEST['action'], ['comment_list', 'comment_add', 'comment_edit', 'comment_delete'], true)) {
    header('Content-Type: application/json');
    $action = $_REQUEST['action'];

    // Every comment action needs to know the comment belongs to a task this
    // user actually owns - tasks aren't shared between accounts here, so
    // checking tasks.user_id is enough (no separate collaborators table).
    function commentBelongsToUser($pdo, $comment_id, $user_id) {
        $stmt = $pdo->prepare("SELECT c.id FROM task_comments c JOIN tasks t ON t.id = c.task_id WHERE c.id = ? AND t.user_id = ?");
        $stmt->execute([$comment_id, $user_id]);
        return (bool)$stmt->fetchColumn();
    }

    try {
        if ($action === 'comment_list') {
            $task_id = (int)($_REQUEST['task_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT c.id, c.body, c.created_at, u.name AS user_name FROM task_comments c JOIN users u ON u.id = c.user_id JOIN tasks t ON t.id = c.task_id WHERE c.task_id = ? AND t.user_id = ? ORDER BY c.created_at ASC");
            $stmt->execute([$task_id, $user_id]);
            echo json_encode(['comments' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            exit;
        }

        if ($action === 'comment_add') {
            $task_id = (int)($_POST['task_id'] ?? 0);
            $body = trim($_POST['body'] ?? '');

            $stmt = $pdo->prepare("SELECT id FROM tasks WHERE id = ? AND user_id = ?");
            $stmt->execute([$task_id, $user_id]);
            if (!$stmt->fetchColumn() || $body === '') {
                echo json_encode(['error' => 'invalid']);
                exit;
            }

            $stmt = $pdo->prepare("INSERT INTO task_comments (task_id, user_id, body) VALUES (?, ?, ?)");
            $stmt->execute([$task_id, $user_id, $body]);
            $newId = $pdo->lastInsertId();

            $stmt = $pdo->prepare("SELECT id, body, created_at FROM task_comments WHERE id = ?");
            $stmt->execute([$newId]);
            echo json_encode(['comment' => $stmt->fetch(PDO::FETCH_ASSOC)]);
            exit;
        }

        if ($action === 'comment_edit') {
            $comment_id = (int)($_POST['comment_id'] ?? 0);
            $body = trim($_POST['body'] ?? '');

            if ($body === '' || !commentBelongsToUser($pdo, $comment_id, $user_id)) {
                echo json_encode(['error' => 'invalid']);
                exit;
            }

            $stmt = $pdo->prepare("UPDATE task_comments SET body = ? WHERE id = ?");
            $stmt->execute([$body, $comment_id]);
            echo json_encode(['success' => true]);
            exit;
        }

        if ($action === 'comment_delete') {
            $comment_id = (int)($_POST['comment_id'] ?? 0);

            if (!commentBelongsToUser($pdo, $comment_id, $user_id)) {
                echo json_encode(['error' => 'invalid']);
                exit;
            }

            $stmt = $pdo->prepare("DELETE FROM task_comments WHERE id = ?");
            $stmt->execute([$comment_id]);
            echo json_encode(['success' => true]);
            exit;
        }
    } catch (PDOException $e) {
        // Most likely migration_add_task_comments.sql hasn't been run yet.
        echo json_encode(['error' => 'comments_table_missing']);
        exit;
    }
}

// 4g. POST/GET HANDLER (AJAX): PROJECT COMMENTS - list / add
// The "Project comments" modal (the "..." menu -> project name discussion
// panel) used to keep comments in a plain JS object (projectCommentsStore)
// that reset on every page reload - so anything typed there looked posted
// for a moment and then vanished the next time the modal or page loaded.
// These persist to project_comments (migration_add_project_comments.sql)
// instead, the same fix already applied to task comments above.
if (isset($_REQUEST['action']) && in_array($_REQUEST['action'], ['project_comment_list', 'project_comment_add'], true)) {
    header('Content-Type: application/json');
    $pcAction = $_REQUEST['action'];

    try {
        if ($pcAction === 'project_comment_list') {
            $project_id = (int)($_REQUEST['project_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT c.id, c.body, c.created_at FROM project_comments c JOIN projects p ON p.id = c.project_id WHERE c.project_id = ? AND p.user_id = ? ORDER BY c.created_at ASC");
            $stmt->execute([$project_id, $user_id]);
            echo json_encode(['comments' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            exit;
        }

        if ($pcAction === 'project_comment_add') {
            $project_id = (int)($_POST['project_id'] ?? 0);
            $body = trim($_POST['body'] ?? '');

            $stmt = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND user_id = ?");
            $stmt->execute([$project_id, $user_id]);
            if (!$stmt->fetchColumn() || $body === '') {
                echo json_encode(['error' => 'invalid']);
                exit;
            }

            $stmt = $pdo->prepare("INSERT INTO project_comments (project_id, user_id, body) VALUES (?, ?, ?)");
            $stmt->execute([$project_id, $user_id, $body]);
            $newId = $pdo->lastInsertId();

            $stmt = $pdo->prepare("SELECT id, body, created_at FROM project_comments WHERE id = ?");
            $stmt->execute([$newId]);
            echo json_encode(['comment' => $stmt->fetch(PDO::FETCH_ASSOC)]);
            exit;
        }
    } catch (PDOException $e) {
        // Most likely migration_add_project_comments.sql hasn't been run yet.
        echo json_encode(['error' => 'project_comments_table_missing']);
        exit;
    }
}

// "Share via WhatsApp" - fires on a single click, no wa.me tab, no manual
// send. Builds the message server-side from the DB (so it's accurate even
// if the row's on-page data attributes are stale) and pushes it straight
// out to every number in whatsapp_config.php via the WhatsApp Cloud API.
if (isset($_REQUEST['action']) && $_REQUEST['action'] === 'whatsapp_share') {
    header('Content-Type: application/json');

    $task_id = (int)($_POST['task_id'] ?? 0);
    $status  = trim($_POST['status'] ?? '') === 'completed' ? 'Completed ✅' : 'Not completed ❌';

    $stmt = $pdo->prepare("SELECT t.*, p.name AS project_name FROM tasks t LEFT JOIN projects p ON p.id = t.project_id WHERE t.id = ? AND t.user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $task = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$task) {
        echo json_encode(['error' => 'invalid_task']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT body, created_at FROM task_comments WHERE task_id = ? ORDER BY created_at ASC");
    $stmt->execute([$task_id]);
    $comments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $commentsText = 'No comments';
    if ($comments) {
        $lines = [];
        foreach ($comments as $i => $c) {
            $lines[] = ($i + 1) . '. ' . $c['body'] . ' (' . $c['created_at'] . ')';
        }
        $commentsText = implode("\n", $lines);
    }

    $durHours = (int)($task['total_hours'] ?? 0);
    $durMinutes = (int)($task['total_minutes'] ?? 0);
    $durationText = ($durHours > 0 || $durMinutes > 0) ? ($durHours . 'h ' . $durMinutes . 'm') : 'Not set';

    $message = "📋 *Task Update*\n" .
        "*Task:* " . $task['title'] . "\n" .
        "*Project:* " . ($task['project_name'] ?? 'Project') . "\n" .
        "*Description:* " . (!empty($task['description']) ? $task['description'] : '-') . "\n" .
        "*Due Date:* " . ($task['due_date'] ?? 'Not set') . "\n" .
        "*Time Duration:* " . $durationText . "\n" .
        "*Priority:* P" . (int)($task['priority'] ?? 4) . "\n" .
        "*Status:* " . $status . "\n" .
        "*Comments:*\n" . $commentsText;

    $waConfig = require __DIR__ . '/whatsapp_config.php';

    if (strpos($waConfig['access_token'], 'PASTE_YOUR') !== false) {
        echo json_encode(['error' => 'not_configured']);
        exit;
    }

    $numbers = [];
    foreach ($waConfig['recipients'] as $n) {
        $numbers[] = $n;
    }

    $results = [];
    foreach ($numbers as $number) {
        // Call WhatsApp Cloud API here
        $ch = curl_init("https://graph.facebook.com/{$waConfig['api_version']}/{$waConfig['phone_number_id']}/messages");
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $waConfig['access_token'],
            'Content-Type: application/json',
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'messaging_product' => 'whatsapp',
            'to'                => $number,
            'type'              => 'text',
            'text'              => ['body' => $message],
        ]));
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        $results[$number] = [
            'ok'        => ($httpCode >= 200 && $httpCode < 300),
            'http_code' => $httpCode,
            'error'     => $curlErr ?: null,
            'response'  => json_decode($response, true),
        ];
    }

    echo json_encode(['success' => true, 'results' => $results]);
    exit;
}
// If the tasks table doesn't have parent_id yet (migration not run), every task
// is simply treated as a root task - so the app keeps working either way.
function buildTaskTree(array $flatTasks) {
    $byId = [];
    foreach ($flatTasks as $t) {
        $t['children'] = [];
        $byId[$t['id']] = $t;
    }

    $roots = [];
    foreach ($byId as $id => $t) {
        $parentId = $t['parent_id'] ?? null;
        if ($parentId && isset($byId[$parentId])) {
            $byId[$parentId]['children'][] = $id;
        } else {
            $roots[] = $id;
        }
    }

    return ['byId' => $byId, 'roots' => $roots];
}

// HELPER: Recursively prints a task row and its children, indented, with an
// expand/collapse chevron and a sub-task count badge when it has children.
function renderTaskNode($nodeId, array $tree, array $projectNamesById, $depth = 0) {
    $task = $tree['byId'][$nodeId];
    $childIds = $task['children'];
    $hasChildren = count($childIds) > 0;
    $parentId = $task['parent_id'] ?? '';

    echo '<div class="task-node">';
    echo '<div class="task-row" style="padding-left:' . ((int)$depth * 24) . 'px;"';
    echo ' data-id="' . (int)$task['id'] . '"';
    echo ' data-parent-id="' . htmlspecialchars((string)$parentId) . '"';
    echo ' data-children="' . htmlspecialchars(implode(',', $childIds)) . '"';
    echo ' data-title="' . htmlspecialchars($task['title']) . '"';
    echo ' data-description="' . htmlspecialchars($task['description'] ?? '') . '"';
    echo ' data-project="' . htmlspecialchars($projectNamesById[$task['project_id']] ?? 'Project') . '"';
    echo ' data-date="' . htmlspecialchars($task['due_date']) . '"';
    echo ' data-priority="' . (int)($task['priority'] ?? 4) . '"';
    // Time Duration is now just two plain ints (total_hours/total_minutes)
    // instead of an absolute reminder_time timestamp diffed against
    // created_at - no more timezone conversion needed to get this right.
    echo ' data-total-hours="' . (int)($task['total_hours'] ?? 0) . '"';
    echo ' data-total-minutes="' . (int)($task['total_minutes'] ?? 0) . '"';
    echo ' data-created="' . htmlspecialchars($task['created_at'] ?? '') . '"';
    echo ' data-attachment="' . htmlspecialchars($task['attachment'] ?? '') . '"';
    echo ' onclick="openTaskDetail(this)">';

    if ($hasChildren) {
        echo '<span class="task-chevron" onclick="toggleTaskChildren(' . (int)$task['id'] . ', event)">⌄</span>';
    } else {
        echo '<span class="task-chevron-spacer"></span>';
    }

    echo '<span class="radio-check" onclick="event.stopPropagation()"></span>';
    echo '<div class="task-body">';
    // Priority flag shown right next to the title, colored to match P1-P4
    // (same colors/values the task-detail panel's Priority select uses), so
    // a task's priority is visible at a glance in the list and can be
    // compared directly against what the detail popup shows for it.
    $rowPriority = (int)($task['priority'] ?? 4);
    $priorityColors = [1 => '#e03131', 2 => '#eb8909', 3 => '#246fe0', 4 => '#9ca3af'];
    $priorityColor = $priorityColors[$rowPriority] ?? $priorityColors[4];

    echo '<div class="task-text">' . htmlspecialchars($task['title']) .
        ' <span class="task-priority-flag" style="display:inline-flex; align-items:center; gap:3px; color:' . $priorityColor . '; font-size:13px; font-weight:600; white-space:nowrap; vertical-align:middle;">' .
        '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" style="flex:none;"><path d="M5 3v18h2v-6h11l-2.5-4.5L18 6H7V3H5z"/></svg>' .
        ' P' . $rowPriority . '</span>' .
        '</div>';
echo '<div class="task-comment-box" onclick="event.stopPropagation(); openTaskDetail(this.closest(\'.task-row\'));">';
echo '<button class="comment-icon" style="border:none;"></button>';
echo '<button class="comment-count" style="border: none; background: none;">💬</button>';
echo '</div>';
    if ($hasChildren) {
        echo '<div class="task-subtask-badge">🔗 0/' . count($childIds) . '</div>';
    }
    if (!empty($task['description'])) {
        echo '<div class="task-desc">' . htmlspecialchars($task['description']) . '</div>';
    }
    if (!empty($task['attachment'])) {
        echo '<div class="task-attachment"><a href="' . htmlspecialchars($task['attachment']) . '" target="_blank" class="attachment-link">📎 Attachment (' . htmlspecialchars(basename($task['attachment'])) . ')</a></div>';
    }

    echo '</div>'; // .task-body

    // Time Duration badge - stored as plain total_hours/total_minutes ints
    // now, so no computation needed here at all. Sibling of .task-body (not
    // nested inside it) so margin-left:auto in that CSS actually pushes it
    // to the right edge of the row.
    $durHours = (int)($task['total_hours'] ?? 0);
    $durMinutes = (int)($task['total_minutes'] ?? 0);
    if ($durHours > 0 || $durMinutes > 0) {
        echo '<div class="task-reminder-badge">' .
            '<span class="task-reminder-label">Hours:</span> <span class="task-reminder-value">' . $durHours . '</span>' .
            '<span class="task-reminder-label">Minutes:</span> <span class="task-reminder-value">' . $durMinutes . '</span>' .
            '</div>';
    }

    echo '</div>'; // .task-row

    if ($hasChildren) {
        echo '<div class="task-children" id="children-' . (int)$task['id'] . '">';
        foreach ($childIds as $childId) {
            renderTaskNode($childId, $tree, $projectNamesById, $depth + 1);
        }
        echo '</div>';
    }
    echo '</div>'; // .task-node
}

// 5. FETCH PROJECTS & TASKS
try {
    $stmtProjects = $pdo->prepare("SELECT * FROM projects WHERE user_id = ? ORDER BY sort_order ASC, id ASC");
    $stmtProjects->execute([$user_id]);
} catch (PDOException $e) {
    // sort_order column doesn't exist yet - fall back to plain id order
    $stmtProjects = $pdo->prepare("SELECT * FROM projects WHERE user_id = ? ORDER BY id ASC");
    $stmtProjects->execute([$user_id]);
}
$all_projects = $stmtProjects->fetchAll(PDO::FETCH_ASSOC);
$projectNamesById = array_column($all_projects, 'name', 'id');

// Sidebar should hide archived projects, but task popups still need their
// names (via $projectNamesById above) in case an archived project's task
// shows up in "Today". Falls back to showing everything if the 'archived'
// column doesn't exist yet (migration_add_project_archived.sql not run).
$visibleProjects = array_filter($all_projects, function ($p) {
    return empty($p['archived']);
});

// SIDEBAR: counts + colors for the full nav (Inbox/Today badges, per-project counts, project dot colors)
$stmtTodayCount = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND due_date = ?");
$stmtTodayCount->execute([$user_id, date('Y-m-d')]);
$sidebarTodayCount = (int)$stmtTodayCount->fetchColumn();

$inboxProjectId = null;
foreach ($all_projects as $p) {
    if (strcasecmp($p['name'], 'Inbox') === 0) { $inboxProjectId = $p['id']; break; }
}
$sidebarInboxCount = 0;
if ($inboxProjectId) {
    $stmtInboxCount = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND project_id = ?");
    $stmtInboxCount->execute([$user_id, $inboxProjectId]);
    $sidebarInboxCount = (int)$stmtInboxCount->fetchColumn();
}

$projectColorPalette = ['#d1453b', '#eb8909', '#8b3ffa', '#0a90d9', '#3358f4', '#d6409f', '#12a150', '#0f7ea1', '#e8306b', '#5c8a00'];
$projectTaskCounts = [];
$projectColors = [];
foreach ($all_projects as $p) {
    $stmtC = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND project_id = ?");
    $stmtC->execute([$user_id, $p['id']]);
    $projectTaskCounts[$p['id']] = (int)$stmtC->fetchColumn();
    $projectColors[$p['id']] = $projectColorPalette[$p['id'] % count($projectColorPalette)];
}

if ($active_project_id) {
    // Priority first (P1 = most urgent, sorts to the top; P4 = default,
    // sorts to the bottom), then creation order as a tiebreaker within the
    // same priority - previously this only ordered by id, so a low-priority
    // task created first would sit above higher-priority tasks added later.
    $stmtTasks = $pdo->prepare("SELECT * FROM tasks WHERE user_id = ? AND project_id = ? ORDER BY priority ASC, id ASC");
    $stmtTasks->execute([$user_id, $active_project_id]);
    $tasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);
    $taskTree = buildTaskTree($tasks);

    $stmtCurrentProject = $pdo->prepare("SELECT name FROM projects WHERE id = ?");
    $stmtCurrentProject->execute([$active_project_id]);
    $page_title = $stmtCurrentProject->fetchColumn() ?: 'Project';
} else {
    $stmtTasks = $pdo->prepare("SELECT * FROM tasks WHERE user_id = ? AND due_date = ? ORDER BY id DESC");
    $stmtTasks->execute([$user_id, date('Y-m-d')]);
    $tasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);
    $taskTree = buildTaskTree($tasks);
    $page_title = 'Today';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - Todoist</title>
    <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?: time() ?>">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        /* A handful of newer elements (comment icon, "..." menu triggers, etc.)
           never got their own cursor style, so they showed the default arrow
           on hover even though they're clickable. This covers every button
           and anything with an onclick handler in one place instead of
           tracking down each selector individually. */
        button, [onclick] { cursor: pointer; }

        /* Flash banner for upload errors (attachment too large, etc.) - shown
           once at the top of the page after a redirect, then cleared. */
        .error-msg { background-color: #fde8e8; color: #c53727; padding: 10px 14px; border-radius: 6px; font-size: 13px; }

        .avatar { width: 26px; height: 26px; border-radius: 50%; display: flex; align-items: center; justify-content: center; flex: none; background: #058527; color: #fff; font-weight: 700; font-size: 12px; }
        .plus-circle { width: 26px; height: 26px; border-radius: 50%; background: #e44232; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 16px; flex: none; line-height: 1; }
        .row-icon-slot { width: 26px; flex: none; display: flex; align-items: center; justify-content: flex-start; }
        .user-info { display: flex; align-items: center; gap: 10px; }
        .btn-add-task-round { display: flex; align-items: center; gap: 10px; }
        .nav-item.sub-item { gap: 10px; }
        .projects-header { display: flex; justify-content: space-between; align-items: center; padding: 12px 12px 6px; font-size: 13px; font-weight: 700; color: #444; position: relative; }
        .project-actions { display: flex; gap: 4px; }
        .icon-btn { background: none; border: none; cursor: pointer; padding: 2px 6px; border-radius: 4px; color: #444; font-size: 14px; }
        .icon-btn:hover { background-color: #e8e8e8; }

        /* FIXED DROPDOWN POSITIONING HERE */
        .dropdown-menu { 
            display: none; 
            position: absolute; 
            top: 100%; 
            left: 8px; /* Positioned to open towards the right, avoiding text overlap */
            background: #fff; 
            border: 1px solid #e5e5e5; 
            border-radius: 8px; 
            box-shadow: 0 4px 12px rgba(0,0,0,0.15); 
            width: 180px; 
            z-index: 100; 
            padding: 4px 0; 
        }
        .dropdown-menu.show { display: block; }
        .dropdown-item { display: flex; align-items: center; gap: 8px; padding: 8px 12px; font-size: 13px; color: #333; text-decoration: none; cursor: pointer; }
        .dropdown-item:hover { background: #f5f5f5; }

        /* USER ACCOUNT DROPDOWN */
        .user-header { position: relative; }
        .user-info { cursor: pointer; display: flex; align-items: center; gap: 6px; padding: 4px 8px; border-radius: 6px; }
        .user-info:hover { background-color: #eee; }

        .account-dropdown-menu {
            display: none;
            position: absolute;
            top: 45px;
            left: 8px;
            width: 240px;
            background: #ffffff;
            border: 1px solid #e5e5e5;
            border-radius: 10px;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
            z-index: 1000;
            padding: 6px 0;
            font-size: 13px;
        }
        .account-dropdown-menu.show { display: block; }

        .acc-menu-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 14px;
            color: #333;
            text-decoration: none;
            cursor: pointer;
        }
        .acc-menu-item:hover { background-color: #f5f5f5; }
        .acc-menu-item .item-left { display: flex; align-items: center; gap: 10px; }
        .acc-menu-item .shortcut { color: #888; font-size: 11px; }
        .acc-divider { height: 1px; background: #eee; margin: 4px 0; }

        /* PROJECT PAGE STYLES */
        .project-page-header { margin-bottom: 24px; }
        .project-title { font-size: 28px; font-weight: 700; color: #202020; margin: 0 0 4px 0; }
        .project-subtitle { font-size: 12px; color: #888; }

        /* Trigger Button */
        .btn-add-task-trigger {
            background: none;
            border: none;
            color: #7c7c7c;
            font-size: 14px;
            font-weight: 500;
            cursor: pointer;
            padding: 6px 0;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 8px;
            margin-bottom: 20px;
        }
        .btn-add-task-trigger:hover { color: #333; }
        .btn-add-task-trigger .add-task-plus-icon {
            color: #de4c4a;
            font-weight: 700;
            font-size: 16px;
            line-height: 1;
        }
        .btn-add-task-trigger:hover .add-task-plus-icon { color: #b03634; }

        /* Inline Project Task Card */
        .project-add-task-card {
            border: 1px solid #e5e5e5;
            border-radius: 10px;
            padding: 12px 16px;
            background: #fff;
            box-shadow: 0 1px 4px rgba(0,0,0,0.06);
            margin-top: 10px;
            margin-bottom: 30px;
            position: relative;
        }
        .proj-task-title-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 14px;
            font-weight: 500;
            margin-bottom: 6px;
        }
        .proj-task-desc-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 13px;
            color: #666;
            margin-bottom: 12px;
        }
        .proj-chip-row {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 16px;
            flex-wrap: wrap;
            position: relative;
        }
        .proj-chip-btn {
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 12px;
            color: #555;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .proj-chip-btn:hover { background: #f5f5f5; }

        .proj-card-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-top: 1px solid #f0f0f0;
            padding-top: 12px;
        }
        .inline-project-select {
            border: 1px solid #ddd;
            border-radius: 6px;
            background: #f8f8f8;
            padding: 4px 8px;
            font-size: 12px;
            color: #333;
            outline: none;
            cursor: pointer;
        }
        .proj-footer-right {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .btn-cancel-inline {
            background: #f5f5f5;
            border: 1px solid #ddd;
            color: #444;
            padding: 6px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-cancel-inline:hover { background: #e8e8e8; }

        /* Dropdowns for Inline & Modal */
        .date-picker-wrapper, .reminder-trigger-wrapper, .project-picker-wrapper { position: relative; }
        .date-dropdown, .reminder-dropdown-card {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            margin-top: 6px;
            background: #fff;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            box-shadow: 0 4px 16px rgba(0,0,0,0.15);
            z-index: 1500;
            padding: 10px;
            width: 210px;
        }
        .date-option {
            display: flex;
            justify-content: space-between;
            padding: 6px 8px;
            font-size: 13px;
            border-radius: 4px;
            cursor: pointer;
        }
        .date-option:hover { background: #f5f5f5; }
        .date-day { color: #888; font-size: 11px; }

        /* Time Duration validation */
        .reminder-error-text {
            display: none;
            color: #dc4c3e;
            font-size: 11px;
            margin-top: 4px;
        }
        .proj-chip-btn.reminder-input-error,
        .td-field-value.reminder-input-error {
            border-bottom: 2px solid #dc4c3e;
        }

        /* POPUP FLOATING MODAL OVERLAY */
        .modal {
            display: none;
            position: fixed;
            top: 0; left: 0;
            width: 100vw; height: 100vh;
            background: rgba(0, 0, 0, 0.4);
            z-index: 2000;
            justify-content: center;
            align-items: flex-start;
            padding-top: 80px;
            box-sizing: border-box;
        }
        /* SweetAlert2 popups (e.g. the "Share via WhatsApp" confirm) were
           rendering behind .modal (z-index 2000 > swal2's default ~1060),
           so they got cut off under the task detail card instead of showing
           on top of it. Bump both the overlay and the card above that. */
        .swal2-container {
            z-index: 4000 !important;
        }
        .modal-card {
            background: #fff;
            border-radius: 12px;
            width: 550px;
            max-width: 92%;
            padding: 20px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.25);
            position: relative;
            display: flex;
            flex-direction: column;
            gap: 12px;
            box-sizing: border-box;
        }
        .modal-title-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 16px;
            font-weight: 600;
            color: #202020;
        }
        .modal-desc-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 13px;
            color: #666;
        }
        .modal-footer-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 16px;
            padding-top: 12px;
            border-top: 1px solid #f0f0f0;
        }
        .btn-red-submit {
            background: #de4c4a;
            color: #fff;
            border: none;
            padding: 6px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-red-submit:hover { background: #b03634; }
        .btn-cancel {
            background: #f5f5f5;
            border: 1px solid #ddd;
            color: #444;
            padding: 6px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }

        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.4); z-index: 1000; justify-content: center; align-items: center; }
        .modal-overlay.show { display: flex; }
        .modal-container { background: #fff; border-radius: 10px; width: 450px; max-width: 90%; padding: 20px; box-shadow: 0 8px 24px rgba(0,0,0,0.18); position: relative; }
        .modal-header-row { font-size: 18px; font-weight: 700; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; }
        .close-btn { cursor: pointer; background: none; border: none; font-size: 18px; color: #888; }

        .form-field { margin-bottom: 14px; }
        .form-field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: #333; }
        .form-field input, .form-field textarea { width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; font-size: 14px; box-sizing: border-box; }
        .form-field textarea { resize: vertical; height: 60px; }

        .modal-footer-btns { display: flex; justify-content: flex-end; gap: 8px; margin-top: 20px; }
        .btn-cancel-modal { background: #f5f5f5; border: 1px solid #ccc; padding: 8px 14px; border-radius: 6px; cursor: pointer; font-weight: 600; }
        .btn-red-modal { background: #e44232; color: #fff; border: none; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; }
        .btn-red-modal:hover { background: #c53727; }

        /* Expanded colorful sidebar nav */
        .side-nav-item {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 7px 10px;
            border-radius: 6px;
            font-size: 13.5px;
            font-weight: 500;
            color: #333;
            text-decoration: none;
            cursor: pointer;
        }
        .side-nav-item:hover { background-color: #f5f5f5; }
        .side-nav-item.active { background-color: #fbe7e5; color: #c53727; }
        .side-nav-item .nav-icon { font-size: 15px; width: 18px; text-align: center; }
        .side-nav-item .nav-count { margin-left: auto; font-size: 12px; color: #777; font-weight: 600; }
        .side-nav-list { display: flex; flex-direction: column; gap: 1px; padding: 4px 4px 8px; }

        .project-dot { width: 8px; height: 8px; border-radius: 50%; flex: none; display: inline-block; }
        .nav-item.sub-item {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 7px 12px;
            border-radius: 6px;
            font-size: 13.5px;
            color: #333;
            text-decoration: none;
        }
        .nav-item.sub-item:hover { background-color: #f5f5f5; }
        .nav-item.sub-item.active { background-color: #fbe7e5; color: #c53727; }
        .sub-item .nav-count { margin-left: auto; font-size: 12px; color: #777; font-weight: 600; }
        .browse-all-link { color: #666 !important; font-weight: 500 !important; }

        .sidebar-footer {
            margin-top: auto;
            padding: 12px 14px;
            border-top: 1px solid #eee;
            font-size: 13px;
            color: #666;
            display: flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
        }
        .sidebar-footer:hover { background-color: #f5f5f5; }
        .sidebar { display: flex; flex-direction: column; }
        .user-header { display: flex; align-items: center; justify-content: space-between; padding: 10px 12px; }
        .add-task-row { display: flex; align-items: center; justify-content: space-between; padding: 4px 12px 8px; }

        .bell-icon { position: relative; font-size: 15px; cursor: pointer; }
        .bell-icon .dot { position: absolute; top: -2px; right: -2px; width: 7px; height: 7px; background: #e44232; border-radius: 50%; border: 1.5px solid #fff; }
        .header-right-icons { display: flex; align-items: center; gap: 10px; }
        .sidebar-toggle-icon { font-size: 14px; cursor: pointer; color: #444; padding: 3px 5px; border-radius: 4px; }
        .sidebar-toggle-icon:hover { background-color: #eee; }
        .app-layout { display: flex; }
        .sidebar { transition: margin-left 0.15s ease, opacity 0.1s ease; }
        .sidebar.sidebar-collapsed { margin-left: -260px; opacity: 0; pointer-events: none; }
        .main-content { flex: 1; transition: margin-left 0.15s ease; }
        .reopen-sidebar-btn {
            display: none;
            position: fixed;
            top: 14px;
            left: 14px;
            z-index: 50;
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 6px;
            width: 30px;
            height: 30px;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 14px;
            color: #666;
        }
        .reopen-sidebar-btn.show { display: flex; }
        .reopen-sidebar-btn:hover { background-color: #f5f5f5; }

        #projectDropdown { margin-top: 2px; min-width: 160px; padding: 6px 0; }

        /* Collapsible "My Projects" chevron */
        .projects-chevron {
            font-size: 11px;
            color: #888;
            width: 12px;
            display: inline-block;
        }

        /* Per-project row + hover-revealed "..." button */
        .project-row-wrapper {
            position: relative;
            display: flex;
            align-items: center;
        }

        .project-row-wrapper .nav-item {
            flex: 1;
        }

        .project-more-btn {
            display: none;
            position: absolute;
            right: 6px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            cursor: pointer;
            font-size: 13px;
            color: #888;
            padding: 4px 6px;
            border-radius: 4px;
        }

        .project-row-wrapper:hover .project-more-btn {
            display: block;
        }

        .project-more-btn:hover {
            background-color: #e5e5e5;
        }

        .project-context-menu {
            width: 200px;
        }

        .browse-all-projects {
            padding-left: 12px;
            color: #666;
            font-size: 13px;
            margin-top: 4px;
        }

        /* EDIT PROJECT MODAL */
        .edit-help-icon {
            font-size: 12px;
            color: #999;
            cursor: help;
        }

        .char-counter {
            float: right;
            font-size: 11px;
            color: #999;
            font-weight: normal;
        }

        /* PROJECT COMMENTS MODAL */
        .project-comments-container {
            max-width: 480px;
            text-align: center;
        }

        .pc-tabs {
            display: flex;
            justify-content: center;
            gap: 8px;
            margin: 4px 0 24px;
        }

        .pc-tab {
            background: #f5f5f5;
            border: none;
            border-radius: 20px;
            padding: 6px 16px;
            font-size: 13px;
            font-weight: 600;
            color: #666;
            cursor: pointer;
        }

        .pc-tab.active {
            background: #202020;
            color: #fff;
        }

        .pc-empty-state {
            padding: 20px 30px 30px;
            color: #666;
            font-size: 13px;
        }

        .pc-empty-icon {
            font-size: 40px;
            margin-bottom: 12px;
        }

        .pc-comment-box {
            text-align: left;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            padding: 10px;
            margin-top: 8px;
        }

        .pc-comment-box textarea {
            width: 100%;
            border: none;
            outline: none;
            font-size: 13px;
            font-family: inherit;
            resize: none;
            min-height: 20px;
            margin-bottom: 8px;
        }

        .pc-comment-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
    </style>
</head>
<body>
<?php if (isset($_GET['delete_error'])): ?>
<script>Swal.fire({ icon: 'error', title: 'Could not delete that project', text: 'Please try again.' });</script>
<?php endif; ?>
<div class="app-layout">

    <!-- SIDEBAR -->
    <aside class="sidebar">
        <div class="user-header">
            <div class="user-info" onclick="toggleAccountDropdown(event)">
                <span class="row-icon-slot"><span class="avatar"><?= htmlspecialchars($userInitial) ?></span></span>
                <span class="username"><?= htmlspecialchars($userName) ?></span>
                <span class="chevron"></span>
            </div>
            <div class="header-right-icons">
                
                <span class="sidebar-toggle-icon" title="Open/close sidebar" onclick="toggleSidebar(event)">🗖</span>
            </div>

            <!-- ACCOUNT MENU DROPDOWN -->
            <div class="account-dropdown-menu" id="accountDropdown">
                <div class="acc-menu-item">
                    <div class="item-left">
                        <span class="avatar" style="width:20px; height:20px; font-size:11px; line-height:20px; text-align:center; display:inline-block; border-radius:50%; background:#058527; color:#fff; font-weight:bold;"><?= htmlspecialchars($userInitial) ?></span>
                        <div>
                            <strong><?= htmlspecialchars($userName) ?></strong>
                            <div style="font-size:11px; color:#888;"><?= count($tasks) ?>/5 tasks</div>
                        </div>
                    </div>
                    
                </div>
            

                <a href="logout.php" class="acc-menu-item">
                    <div class="item-left"><span>🚪</span> Log out</div>
                </a>

                <div class="acc-divider"></div>

               
            </div>
        </div>

        <!-- SIDEBAR ADD TASK -->
        <div class="add-task-row">
            <button type="button" class="btn-add-task-round" onclick="openModal('addTaskModal')">
                <span class="row-icon-slot"><span class="plus-circle">+</span></span>
                <span class="add-task-text">Add task</span>
            </button>
            <span class="nav-icon" title="Board view" style="color:#7fba00; cursor:pointer;"></span>
        </div>

        <div class="sidebar-section">
            <div class="projects-header" onclick="toggleProjectsList()" style="cursor:pointer;">
                <span style="display:flex; align-items:center; gap:10px;">
                    <span class="row-icon-slot">
                        <span style="width:20px; height:20px; border-radius:5px; background:#158fad; color:#fff; font-size:11px; font-weight:700; display:flex; align-items:center; justify-content:center;"><?= htmlspecialchars($userInitial) ?></span>
                    </span>
                    My Projects
                    <span class="projects-chevron" id="projectsChevron" style="font-size:11px; color:#888;">⌄</span>
                </span>
                <div class="project-actions">
                    <button type="button" class="icon-btn" onclick="event.stopPropagation(); toggleProjectDropdown(event)">+</button>
                </div>

                <div class="dropdown-menu" id="projectDropdown">
                    <div class="dropdown-item" onclick="openProjectModal()">
                        <span>#</span> Add project
                    </div>
                </div>
            </div>

            <div class="section-items" id="projectsListWrapper">
                <?php foreach ($visibleProjects as $p): ?>
                    <?php if (empty($p['is_workspace']) && strcasecmp($p['name'], 'Inbox') !== 0): ?>
                        <div class="project-row-wrapper">
                            <a href="index.php?project=<?= $p['id'] ?>" class="nav-item sub-item <?= $active_project_id == $p['id'] ? 'active' : '' ?>">
                                <span class="row-icon-slot"><span class="project-dot" style="background-color: <?= htmlspecialchars($projectColors[$p['id']]) ?>;"></span></span>
                                <?= htmlspecialchars($p['name']) ?>
                            </a>
                            <button type="button" class="project-more-btn" onclick="event.preventDefault(); event.stopPropagation(); toggleProjectMenu(event, <?= (int)$p['id'] ?>)">•••</button>
                            <div class="dropdown-menu project-context-menu" id="projectMenu-<?= (int)$p['id'] ?>">
                                <div class="dropdown-item" onclick="openAddProjectModal('above', <?= (int)$p['id'] ?>)">↑ Add project above</div>
                                <div class="dropdown-item" onclick="openAddProjectModal('below', <?= (int)$p['id'] ?>)">↓ Add project below</div>
                                <div class="dropdown-item" onclick="openEditProjectModal(<?= (int)$p['id'] ?>, <?= htmlspecialchars(json_encode($p['name']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($p['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)">✏️ Edit</div>
                                <div class="dropdown-item" style="color:#dc4c3e;" onclick="deleteProject(<?= (int)$p['id'] ?>, <?= htmlspecialchars(json_encode($p['name']), ENT_QUOTES, 'UTF-8') ?>)">🗑️ Delete</div>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>

           
        </div>
    </aside>

    <!-- Hidden forms used by the project "..." menu -->
    <form id="duplicateProjectForm" method="POST" style="display:none;">
        <input type="hidden" name="action" value="duplicate_project">
        <input type="hidden" name="project_id" id="duplicateProjectIdInput" value="">
    </form>
    <form id="archiveProjectForm" method="POST" style="display:none;">
        <input type="hidden" name="action" value="archive_project">
        <input type="hidden" name="project_id" id="archiveProjectIdInput" value="">
    </form>
    <form id="deleteProjectForm" method="POST" style="display:none;">
        <input type="hidden" name="action" value="delete_project">
        <input type="hidden" name="project_id" id="deleteProjectIdInput" value="">
    </form>

    <button type="button" class="reopen-sidebar-btn" id="reopenSidebarBtn" title="Open sidebar" onclick="toggleSidebar(event)">🗖</button>


    <!-- MAIN CONTENT AREA -->
    <main class="main-content">
        <div class="content-wrapper" style="padding-top: 30px;">

            <?php if (!empty($_SESSION['attachment_error'])): ?>
                <div class="error-msg" style="margin-bottom:16px;"><?= htmlspecialchars($_SESSION['attachment_error']) ?></div>
                <?php unset($_SESSION['attachment_error']); ?>
            <?php endif; ?>

            <!-- Project Header -->
            <div class="project-page-header">
                <h1 class="project-title"><?= htmlspecialchars($page_title) ?></h1>
                <div class="project-subtitle">finished this month</div>
            </div>

            <!-- Existing Tasks List (rendered as a nested tree of sub-tasks) -->
            <div class="task-container">
                <?php foreach ($taskTree['roots'] as $rootId): ?>
                    <?php renderTaskNode($rootId, $taskTree, $projectNamesById, 0); ?>
                <?php endforeach; ?>
            </div>

            <!-- Inline "+ Add task" trigger button -->
            <button type="button" class="btn-add-task-trigger" id="btnShowProjectInlineTask" onclick="showProjectInlineTaskForm()">
                <span class="add-task-plus-icon">+</span> <span class="add-task-label">Add task</span>
            </button>

            <?php $inlineDefaultProjectName = ($active_project_id && !empty($projectNamesById[$active_project_id])) ? $projectNamesById[$active_project_id] : ($all_projects[0]['name'] ?? 'Inbox'); ?>
            <?php $inlineDefaultProjectId = $active_project_id ?: ($all_projects[0]['id'] ?? ''); ?>

            <!-- FULLY INTERACTIVE INLINE ADD TASK FORM -->
            <form action="index.php<?= $active_project_id ? '?project=' . htmlspecialchars($active_project_id) : '' ?>" method="POST" enctype="multipart/form-data" class="project-add-task-card" id="projectInlineTaskForm" style="display: none;" onsubmit="return validateInlineTaskForm()">
                <input type="hidden" name="action" value="add_task">
                <input type="hidden" name="due_date" id="inlineDueDateInput" value="<?= date('Y-m-d') ?>">
                <input type="hidden" name="reminder_time" id="inlineReminderInput" value="">
                <input type="hidden" name="project_id" id="inlineProjectInput" value="<?= htmlspecialchars((string)$inlineDefaultProjectId) ?>">

                <div style="display:flex; align-items:center; gap:8px;">
                    <input type="text" name="title" class="proj-task-title-input" placeholder="Task name" required autofocus style="flex:1;" onkeydown="if(event.key==='Enter'){event.preventDefault();this.form.requestSubmit();}">

                    <!-- Inline Time Duration - plain Hours/Minutes fields, always visible -->
                    <div class="reminder-trigger-wrapper" style="display:flex; align-items:center; gap:10px;">
                        <div style="display:flex; align-items:center; gap:6px;">
                            <label for="inlineInputHours" style="font-size:13px; color:#444;">Hours:</label>
                            <input type="number" id="inlineInputHours" min="0" style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px;" oninput="clampReminderInput(this)">
                        </div>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <label for="inlineInputMinutes" style="font-size:13px; color:#444;">Minutes:</label>
                            <input type="number" id="inlineInputMinutes" min="0" max="59" style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px;" oninput="clampReminderInput(this)">
                        </div>
                        <div class="reminder-error-text" id="inlineReminderErrorText">Please fill time</div>
                    </div>
                </div>
                <textarea name="description" class="proj-task-desc-input" placeholder="Description" rows="2" style="width:100%; resize:vertical; font-family:inherit;"></textarea>

                <div class="proj-chip-row">
                    <!-- Inline Project Picker (matches the "# project" chip in real Todoist's
                         quick-add box, instead of a plain <select> tucked in the footer) -->
                    <div class="project-picker-wrapper" style="position: relative;">
                        <button type="button" class="proj-chip-btn" onclick="toggleInlineProjectPicker(event)">
                            # <span id="inlineSelectedProjectText"><?= htmlspecialchars($inlineDefaultProjectName) ?></span>
                        </button>
                        <div id="inlineProjectPickerDropdown" class="date-dropdown">
                            <?php foreach ($all_projects as $p): ?>
                                <div class="date-option" onclick="selectInlineProject('<?= (int)$p['id'] ?>', '<?= htmlspecialchars(addslashes($p['name']), ENT_QUOTES) ?>')">
                                    <span># <?= htmlspecialchars($p['name']) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Inline Date Button -->
                    <div class="date-picker-wrapper">
                        <button type="button" class="proj-chip-btn" onclick="toggleInlineDatePicker(event)">
                            📅 <span id="inlineSelectedDateText">Date</span>
                        </button>
                        <div id="inlineDatePickerDropdown" class="date-dropdown">
                            <div class="date-option" onclick="selectInlineQuickDate('Today', '<?= date('Y-m-d') ?>')">
                                <span>📅 Today</span> <span class="date-day"><?= date('D') ?></span>
                            </div>
                            <div class="date-option" onclick="selectInlineQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')">
                                <span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span>
                            </div>
                            <div class="date-option" onclick="selectInlineQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')">
                                <span>🛋️ This weekend</span> <span class="date-day">Sat</span>
                            </div>
                            <div class="date-custom-picker" style="padding: 6px 8px;">
                                <label style="font-size: 11px;">Pick date:</label>
                                <input type="date" id="inlineCustomDateInput" style="width: 100%; border: 1px solid #ccc; border-radius: 4px;" onchange="selectInlineCustomDate(this.value)">
                            </div>
                        </div>
                    </div>

                    <!-- Inline Attachment Button -->
                    <div class="attachment-wrapper">
                        <button type="button" class="proj-chip-btn" onclick="triggerInlineFileInput()">
                            📎 <span id="inlineAttachmentLabel">Attachment</span>
                        </button>
                        <input type="file" name="attachment" id="inlineFileInput" style="display: none;" onchange="updateInlineFileName(this)">
                    </div>

                    <!-- Inline Priority Selector -->
                    <div class="priority-wrapper">
                        <select name="priority" class="proj-chip-btn" style="border:1px solid #ddd; padding:3px 6px;">
                            <option value="1">🚩 Priority 1</option>
                            <option value="2">🚩 Priority 2</option>
                            <option value="3">🚩 Priority 3</option>
                            <option value="4" selected>🚩 Priority 4</option>
                        </select>
                    </div>

                </div>

                <div class="proj-card-footer">
                    <div></div>

                    <div class="proj-footer-right">
                        <button type="button" class="btn-cancel-inline" onclick="hideProjectInlineTaskForm()">Cancel</button>
                        <button type="submit" class="btn-red-submit">Add task</button>
                    </div>
                </div>
            </form>

        </div>
    </main>

</div>

<!-- ADD PROJECT MODAL -->
<div class="modal-overlay" id="addProjectModal">
    <div class="modal-container">
        <div class="modal-header-row">
            <span>Add project</span>
            <button type="button" class="close-btn" onclick="closeProjectModal()">✕</button>
        </div>
        <form method="POST" action="index.php">
            <input type="hidden" name="action" value="add_project">
            <input type="hidden" name="position" id="addProjectPosition" value="">
            <input type="hidden" name="reference_project_id" id="addProjectReferenceId" value="">

            <div class="form-field">
                <label for="pname">Name</label>
                <input type="text" id="pname" name="project_name" maxlength="120" placeholder="Project name" required>
            </div>

            <div class="form-field">
                <label for="pdesc">Description</label>
                <textarea id="pdesc" name="project_description" placeholder="Add a description"></textarea>
            </div>

            <div class="modal-footer-btns">
                <button type="button" class="btn-cancel-modal" onclick="closeProjectModal()">Cancel</button>
                <button type="submit" class="btn-red-modal">Add</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT PROJECT MODAL -->
<div class="modal-overlay" id="editProjectModal">
    <div class="modal-container">
        <div class="modal-header-row">
            <span>Edit project</span>
            <button type="button" class="close-btn" onclick="closeEditProjectModal()">✕</button>
        </div>
        <form method="POST" action="index.php" onsubmit="return prepareEditProjectSubmit()">
            <input type="hidden" name="action" value="edit_project">
            <input type="hidden" name="project_id" id="editProjectIdInput" value="">

            <div class="form-field">
                <label for="editPname">
                    Name
                    <span class="char-counter" id="editNameCharCounter">0/120</span>
                </label>
                <input type="text" id="editPname" name="project_name" maxlength="120" placeholder="Project name" required oninput="document.getElementById('editNameCharCounter').textContent = this.value.length + '/120'">
            </div>

            <div class="form-field">
                <label for="editPdesc">Description</label>
                <textarea id="editPdesc" name="project_description" placeholder="Add a description"></textarea>
            </div>

            <div class="modal-footer-btns">
                <button type="button" class="btn-cancel-modal" onclick="closeEditProjectModal()">Cancel</button>
                <button type="submit" class="btn-red-modal">Update</button>
            </div>
        </form>
    </div>
</div>

<!-- PROJECT COMMENTS MODAL (persisted via project_comments - see fetchProjectComments/submitProjectComment) -->
<div class="modal-overlay" id="projectCommentsModal">
    <div class="modal-container project-comments-container">
        <div class="modal-header-row">
            <span># <span id="pcProjectName">Project</span></span>
            <button type="button" class="close-btn" onclick="closeProjectCommentsModal()">✕</button>
        </div>

        <div class="pc-tabs">
            <button type="button" class="pc-tab active" id="pcTabComments" onclick="switchProjectCommentsTab('comments')">Comments</button>
            <button type="button" class="pc-tab" id="pcTabActivity" onclick="switchProjectCommentsTab('activity')">Activity</button>
        </div>

        <div id="pcCommentsPane">
            <div id="pcEmptyState" class="pc-empty-state">
                <div class="pc-empty-icon">💬</div>
                <p>Centralize your project's high-level discussions in project comments.</p>
            </div>
            <div id="pcCommentsList" style="display:none;"></div>
        </div>

        <div id="pcActivityPane" style="display:none;">
            <div class="pc-empty-state">
                <div class="pc-empty-icon">📊</div>
                <p>Activity log isn't tracked yet - this would need an activity_log table to record project changes over time.</p>
            </div>
        </div>

        <div class="pc-comment-box" id="pcCommentBox">
            <textarea id="pcCommentInput" placeholder="Comment"></textarea>
            <div class="pc-comment-footer">
                <div class="td-comment-icons">
                    <span title="Attach">📎</span>
                  
                </div>
                <button type="button" class="btn-red-modal" onclick="submitProjectComment()">Comment</button>
            </div>
        </div>
    </div>
</div>

<!-- FLOATING QUICK ADD TASK POPUP -->
<div id="addTaskModal" class="modal" onmousedown="if (event.target === this) { closeModal('addTaskModal'); }">
    <div class="modal-card" onmousedown="event.stopPropagation();">
        <form action="index.php<?= $active_project_id ? '?project=' . htmlspecialchars($active_project_id) : '' ?>" method="POST" enctype="multipart/form-data" id="addTaskModalForm" onsubmit="return validateAddTaskForm()">
            <input type="hidden" name="action" value="add_task">
            <input type="hidden" name="reminder_time" id="reminderTimeInput" value="">
            <input type="hidden" name="due_date" id="dueDateInput" value="<?= date('Y-m-d') ?>">
            
            <div style="display:flex; align-items:center; gap:8px;">
                <input type="text" name="title" class="modal-title-input" placeholder="Task name" required autofocus style="flex:1;" onkeydown="if(event.key==='Enter'){event.preventDefault();this.form.requestSubmit();}">

                <!-- Time Duration - plain Hours/Minutes fields, always visible -->
                <div class="reminder-trigger-wrapper" style="display:flex; align-items:center; gap:10px;">
                    <div style="display:flex; align-items:center; gap:6px;">
                        <label for="inputHours" style="font-size:13px; color:#444;">Hours:</label>
                        <input type="number" id="inputHours" min="0" style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px;" oninput="clampReminderInput(this)">
                    </div>
                    <div style="display:flex; align-items:center; gap:6px;">
                        <label for="inputMinutes" style="font-size:13px; color:#444;">Minutes:</label>
                        <input type="number" id="inputMinutes" min="0" max="59" style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px;" oninput="clampReminderInput(this)">
                    </div>
                    <div class="reminder-error-text" id="reminderErrorText">Please fill time</div>
                </div>
            </div>
            <textarea name="description" class="modal-desc-input" placeholder="Description" rows="2" style="width:100%; resize:vertical; font-family:inherit;"></textarea>

            <div class="proj-chip-row" style="margin-top: 10px;">
                <div class="date-picker-wrapper">
                    <button type="button" class="proj-chip-btn" id="datePickerBtn" onclick="toggleDatePicker(event)">
                        📅 <span id="selectedDateText">Date</span>
                    </button>

                    <div id="datePickerDropdown" class="date-dropdown">
                        <div class="date-option" onclick="selectQuickDate('Today', '<?= date('Y-m-d') ?>')">
                            <span>📅 Today</span> <span class="date-day"><?= date('D') ?></span>
                        </div>
                        <div class="date-option" onclick="selectQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')">
                            <span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span>
                        </div>
                        <div class="date-option" onclick="selectQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')">
                            <span>🛋️ This weekend</span> <span class="date-day">Sat</span>
                        </div>
                        <div class="date-custom-picker" style="padding: 6px 8px;">
                            <label style="font-size: 11px;">Pick date:</label>
                            <input type="date" id="customDateInput" style="width:100%; border:1px solid #ccc; border-radius:4px;" onchange="selectCustomDate(this.value)">
                        </div>
                    </div>
                </div>

                <div class="attachment-wrapper">
                    <button type="button" class="proj-chip-btn" onclick="triggerFileInput()">
                        📎 <span id="attachmentLabel">Attachment</span>
                    </button>
                    <input type="file" name="attachment" id="modalFileInput" style="display: none;" onchange="updateFileName(this)">
                </div>

                <div class="priority-wrapper">
                    <select name="priority" class="proj-chip-btn" style="border:1px solid #ddd; padding:4px 8px;">
                        <option value="1">🚩 Priority 1</option>
                        <option value="2">🚩 Priority 2</option>
                        <option value="3">🚩 Priority 3</option>
                        <option value="4" selected>🚩 Priority 4</option>
                    </select>
                </div>

            </div>

            <div class="modal-footer-row">
                <div class="project-selector">
                    <span>📥</span>
                    <select name="project_id" class="inline-project-select">
                        <?php foreach ($all_projects as $p): ?>
                            <option value="<?= $p['id'] ?>" <?= $active_project_id == $p['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="footer-buttons" style="display:flex; gap:8px;">
                    <button type="button" class="btn-cancel" onclick="closeModal('addTaskModal')">Cancel</button>
                    <button type="submit" class="btn-red-submit">Add task</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- TASK DETAIL POPUP (opened when clicking a task row) -->
<div id="taskDetailModal" class="modal" onmousedown="if (event.target === this) { closeModal('taskDetailModal'); }">
    <div class="task-detail-card" onmousedown="event.stopPropagation();">
        <div class="task-detail-topbar">
            <span class="td-project-crumb"># <span id="tdProjectCrumb">Project</span></span>
            <div class="td-topbar-actions">
                <div class="td-more-wrapper" style="position:relative;">
                    <button type="button" class="icon-btn" title="More" onclick="toggleTdMoreMenu(event)">•••</button>
                    <div id="tdMoreMenu" class="dropdown-menu td-more-menu" style="left:auto; right:0; margin-left:0;">
                        <div class="td-more-menu-header" id="tdAddedOn">Added on —</div>
                        <div class="dropdown-item" onclick="duplicateCurrentTask()">📄 Duplicate</div>
                       
                        <div class="dropdown-item" onclick="addCommentsViaEmail()">✉️ Add comments via email</div>
                     
                        <div class="dropdown-item" onclick="shareTaskViaWhatsApp()">🟢 Share via WhatsApp</div>

                        <div class="dropdown-item" style="color:#dc4c3e;" onclick="deleteCurrentTask()"><span>🗑️ Delete</span><span class="td-shortcut-hint">Delete</span></div>
                    </div>
                </div>

                <form id="duplicateTaskForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="duplicate_task">
                    <input type="hidden" name="task_id" id="duplicateTaskIdInput" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                </form>

                <button type="button" class="icon-btn" title="Close" onclick="closeModal('taskDetailModal')">✕</button>
            </div>
        </div>

        <div class="task-detail-body">
            <div class="task-detail-main">
                <div class="td-breadcrumb" id="tdBreadcrumb" style="display:none;" onclick="openParentTask()">
                    <span class="radio-check" style="width:12px;height:12px;"></span>
                    <span id="tdBreadcrumbTitle">Parent</span>
                    <span class="td-breadcrumb-count">🔗 <span id="tdBreadcrumbCount">0</span></span>
                    <span>›</span>
                </div>

                <div class="td-title-row">
                    <span class="radio-check"></span>
                    <div class="td-title" id="tdTitle">Task name</div>
                </div>
                <div class="td-description" id="tdDescription"></div>

                <!-- TASK ATTACHMENT (persisted - add/replace/remove save to the DB immediately) -->
                <div class="td-attachment-row" id="tdAttachmentExisting" style="display:none;">
                    <a href="#" id="tdAttachmentLink" target="_blank" class="attachment-link">📎 <span id="tdAttachmentName"></span></a>
                    <span class="td-attachment-action" onclick="triggerTdAttachmentReplace()">✏️ Edit</span>
                    <span class="td-attachment-action" style="color:#dc4c3e;" onclick="removeTdAttachment()">🗑️ Delete</span>
                </div>
                <a href="#" class="td-add-attachment" id="tdAddAttachmentLink" onclick="event.preventDefault(); triggerTdAttachmentReplace()">📎 Add attachment</a>

                <form id="tdAttachmentForm" method="POST" enctype="multipart/form-data" style="display:none;">
                    <input type="hidden" name="action" value="update_attachment">
                    <input type="hidden" name="task_id" id="tdAttachmentTaskId" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="file" name="attachment" id="tdAttachmentFileInput" onchange="this.form.submit()">
                </form>
                <form id="tdAttachmentRemoveForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="update_attachment">
                    <input type="hidden" name="task_id" id="tdAttachmentRemoveTaskId" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="hidden" name="remove_attachment" value="1">
                </form>
                <form id="tdReminderForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="update_reminder">
                    <input type="hidden" name="task_id" id="tdReminderTaskId" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="hidden" name="reminder_time" id="tdReminderInput" value="">
                    <input type="hidden" name="remove_reminder" id="tdReminderRemoveInput" value="">
                </form>
                <form id="deleteTaskForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="delete_task">
                    <input type="hidden" name="task_id" id="deleteTaskIdInput" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                </form>
                <form id="tdPriorityForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="update_priority">
                    <input type="hidden" name="task_id" id="tdPriorityTaskId" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="hidden" name="priority" id="tdPriorityInput" value="">
                </form>

                <!-- SUB-TASKS (real data, pulled from the current task's children) -->
                <div class="td-subtasks-header" id="tdSubtasksHeader" style="display:none;">
                    <span id="tdSubtasksChevron">⌄</span> Sub-tasks <span id="tdSubtasksCount">0/0</span>
                </div>
                <div class="td-subtasks-list" id="tdSubtasksList"></div>


                <!-- ADD SUB-TASK (real form - saves to the database as a child of this task) -->
                <a href="#" class="td-add-subtask" id="btnShowSubtask" onclick="event.preventDefault(); showSubtaskForm()">+ Add sub-task</a>

                <form class="td-subtask-card" id="subtaskCard" style="display:none;" method="POST" action="index.php?project=<?= (int)$active_project_id ?>" enctype="multipart/form-data" onsubmit="return validateSubtaskForm()">
                    <input type="hidden" name="action" value="add_task">
                    <input type="hidden" name="parent_id" id="subtaskParentIdInput" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="hidden" name="due_date" id="subtaskDueDateInput" value="<?= date('Y-m-d') ?>">
                    <input type="hidden" name="reminder_time" id="subtaskReminderInput" value="">

                    <div style="display:flex; align-items:center; gap:8px;">
                        <input type="text" name="title" class="td-subtask-title" id="subtaskTitleInput" placeholder="Task name" required style="flex:1;" onkeydown="if(event.key==='Enter'){event.preventDefault();this.form.requestSubmit();}">

                        <!-- Time Duration - plain Hours/Minutes fields, always visible -->
                        <div class="reminder-trigger-wrapper" style="display:flex; align-items:center; gap:10px;">
                            <div style="display:flex; align-items:center; gap:6px;">
                                <label for="subtaskInputHours" style="font-size:13px; color:#444;">Hours:</label>
                                <input type="number" id="subtaskInputHours" min="0" style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px;" oninput="clampReminderInput(this)">
                            </div>
                            <div style="display:flex; align-items:center; gap:6px;">
                                <label for="subtaskInputMinutes" style="font-size:13px; color:#444;">Minutes:</label>
                                <input type="number" id="subtaskInputMinutes" min="0" max="59" style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px;" oninput="clampReminderInput(this)">
                            </div>
                            <div class="reminder-error-text" id="subtaskReminderErrorText">Please fill time</div>
                        </div>
                    </div>
                    <textarea name="description" id="subtaskDescriptionInput" class="td-subtask-desc" placeholder="Description" rows="2" style="width:100%; resize:vertical; font-family:inherit;"></textarea>

                    <div class="td-subtask-chip-row">
                        <div class="date-picker-wrapper">
                            <button type="button" class="proj-chip-btn" onclick="toggleSubtaskDatePicker(event)">
                                📅 <span id="subtaskDateText">Date</span>
                            </button>
                            <div id="subtaskDateDropdown" class="date-dropdown">
                                <div class="date-option" onclick="selectSubtaskQuickDate('Today', '<?= date('Y-m-d') ?>')"><span>📅 Today</span> <span class="date-day"><?= date('D') ?></span></div>
                                <div class="date-option" onclick="selectSubtaskQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')"><span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span></div>
                                <div class="date-option" onclick="selectSubtaskQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')"><span>🛋️ This weekend</span> <span class="date-day">Sat</span></div>
                                <div class="date-custom-picker" style="padding:6px 8px;">
                                    <label style="font-size:11px;">Pick date:</label>
                                    <input type="date" style="width:100%; border:1px solid #ccc; border-radius:4px;" onchange="selectSubtaskQuickDate(this.value, this.value)">
                                </div>
                            </div>
                        </div>

                        <div class="attachment-wrapper">
                            <button type="button" class="proj-chip-btn" onclick="triggerSubtaskFileInput()">
                                📎 <span id="subtaskAttachmentLabel">Attachment</span>
                            </button>
                            <input type="file" name="attachment" id="subtaskFileInput" style="display: none;" onchange="updateSubtaskFileName(this)">
                        </div>

                        <select name="priority" class="proj-chip-btn select-chip" id="subtaskPrioritySelect" style="border:1px solid #ddd;">
                            <option value="1">🚩 Priority 1</option>
                            <option value="2">🚩 Priority 2</option>
                            <option value="3">🚩 Priority 3</option>
                            <option value="4" selected>🚩 Priority 4</option>
                        </select>

                    </div>

                    <div class="td-subtask-footer">
                        <span class="td-subtask-project"># <span id="subtaskProjectLabel">Project</span> ⌄</span>
                        <div class="footer-buttons" style="display:flex; gap:8px;">
                            <button type="button" class="btn-cancel" onclick="hideSubtaskForm()">Cancel</button>
                            <button type="submit" class="btn-red-submit">Add task</button>
                        </div>
                    </div>
                </form>

                <div class="td-divider"></div>

                <!-- COMMENTS -->
                <div class="td-comments-header" onclick="toggleComments()">
                    <span id="commentsChevron">⌄</span> Comments <span id="commentsCount">0</span>
                </div>
                <div class="td-comments-list" id="commentsList"></div>

                <div class="td-comment-box">
                    <div class="td-comment-row">
                        <span class="avatar" style="width:26px;height:26px;font-size:12px;"><?= htmlspecialchars($userInitial) ?></span>
                        <textarea id="commentInput" class="td-comment-input" placeholder="Comment" onfocus="showCommentFooter()"></textarea>
                    </div>
                    <div class="td-comment-pending-file" id="commentPendingFile" style="display:none;">
                        📎 <span id="commentPendingFileName"></span>
                        <span class="td-comment-remove-file" onclick="clearPendingCommentFile()">✕</span>
                    </div>
                    <input type="file" id="commentFileInput" style="display:none;" onchange="handleCommentFile(this)">
                    <div class="td-comment-footer" id="commentFooter" style="display:none;">
                        <div class="td-comment-icons">
                            <span title="Attach" onclick="document.getElementById('commentFileInput').click()">📎</span>
                          
                        </div>
                        <div class="footer-buttons" style="display:flex; gap:8px;">
                            <button type="button" class="btn-cancel" onclick="cancelComment()">Cancel</button>
                            <button type="button" class="btn-red-submit" onclick="submitComment()">Comment</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="task-detail-sidebar">
                <div class="td-field">
                    <div class="td-field-label">Project</div>
                    <div class="td-field-value" id="tdProject"># Project</div>
                </div>

                <div class="td-field date-picker-wrapper">
                    <div class="td-field-label">Date</div>
                    <div class="td-field-value" id="tdDate" onclick="toggleTdDatePicker(event)">+ Add date</div>
                    <div id="tdDateDropdown" class="date-dropdown" style="left:auto; right:0;">
                        <div class="date-option" onclick="selectTdQuickDate('Today', '<?= date('Y-m-d') ?>')"><span>📅 Today</span> <span class="date-day"><?= date('D') ?></span></div>
                        <div class="date-option" onclick="selectTdQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')"><span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span></div>
                        <div class="date-option" onclick="selectTdQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')"><span>🛋️ This weekend</span> <span class="date-day">Sat</span></div>
                        <div class="date-custom-picker" style="padding:6px 8px;">
                            <label style="font-size:11px;">Pick date:</label>
                            <input type="date" style="width:100%; border:1px solid #ccc; border-radius:4px;" onchange="selectTdQuickDate(this.value, this.value)">
                        </div>
                    </div>
                </div>

                <div class="td-field">
                    <div class="td-field-label">Priority</div>
                    <select class="td-field-value td-select" id="tdPrioritySelect" onchange="saveTdPriority()">
                        <option value="1">🚩 P1</option>
                        <option value="2">🚩 P2</option>
                        <option value="3">🚩 P3</option>
                        <option value="4" selected>🚩 P4</option>
                    </select>
                </div>

                <div class="td-field reminder-trigger-wrapper">
                    <div class="td-field-label">Time Duration</div>
                    <div style="display:flex; align-items:center; gap:10px; margin-top:4px;">
                        <div style="display:flex; align-items:center; gap:6px;">
                            <label for="tdInputHours" style="font-size:13px; color:#444;">Hours:</label>
                            <input type="number" id="tdInputHours" min="0" readonly style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px; background:#f5f5f5; color:#666;">
                        </div>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <label for="tdInputMinutes" style="font-size:13px; color:#444;">Minutes:</label>
                            <input type="number" id="tdInputMinutes" min="0" max="59" readonly style="width:56px; border:1px solid #ccc; padding:4px; border-radius:4px; background:#f5f5f5; color:#666;">
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<script>
window.currentUserName = <?= json_encode($userName) ?>;
window.currentUserInitial = <?= json_encode($userInitial) ?>;

/* Inline Project Add Task Toggle Functions */
function showProjectInlineTaskForm() {
    document.getElementById('btnShowProjectInlineTask').style.display = 'none';
    document.getElementById('projectInlineTaskForm').style.display = 'block';
}

function hideProjectInlineTaskForm() {
    document.getElementById('projectInlineTaskForm').style.display = 'none';
    document.getElementById('btnShowProjectInlineTask').style.display = 'inline-flex';
}

/* User Account Dropdown Logic */
function toggleAccountDropdown(e) {
    e.stopPropagation();
    const dropdown = document.getElementById('accountDropdown');
    dropdown.classList.toggle('show');
}

/* Sidebar Open/Close Toggle - collapses the sidebar so the page extends full width */
function toggleSidebar(e) {
    if (e) e.stopPropagation();
    const sidebar = document.querySelector('.sidebar');
    const reopenBtn = document.getElementById('reopenSidebarBtn');
    sidebar.classList.toggle('sidebar-collapsed');
    reopenBtn.classList.toggle('show', sidebar.classList.contains('sidebar-collapsed'));
}

/* My Projects Dropdown & Modal Logic */
function toggleProjectDropdown(e) {
    e.stopPropagation();
    const dropdown = document.getElementById('projectDropdown');
    dropdown.classList.toggle('show');
}

function openProjectModal() {
    document.getElementById('addProjectPosition').value = '';
    document.getElementById('addProjectReferenceId').value = '';
    document.getElementById('projectDropdown').classList.remove('show');
    document.getElementById('addProjectModal').classList.add('show');
}

function closeProjectModal() {
    document.getElementById('addProjectModal').classList.remove('show');
}

/* Add project above/below a specific project, from its "..." menu */
function openAddProjectModal(position, referenceProjectId) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    document.getElementById('addProjectPosition').value = position;
    document.getElementById('addProjectReferenceId').value = referenceProjectId;
    document.getElementById('addProjectModal').classList.add('show');
}

/* Edit project modal (name + description) */
function openEditProjectModal(projectId, currentName, currentDescription) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    document.getElementById('editProjectIdInput').value = projectId;
    document.getElementById('editPname').value = currentName;
    document.getElementById('editNameCharCounter').textContent = currentName.length + '/120';
    document.getElementById('editPdesc').value = currentDescription || '';
    document.getElementById('editProjectModal').classList.add('show');
}

function closeEditProjectModal() {
    document.getElementById('editProjectModal').classList.remove('show');
}

function prepareEditProjectSubmit() {
    return document.getElementById('editPname').value.trim() !== '';
}

/* Project comments modal - persisted server-side via project_comments (see
   fetchProjectComments/submitProjectComment below), the same pattern used
   for task comments. */
let currentCommentsProjectId = null;
let projectCommentsStore = {}; // { projectId: [ {id, text, time}, ... ] } - hydrated from the server per project

function openProjectCommentsModal(projectId, projectName) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    currentCommentsProjectId = projectId;
    document.getElementById('pcProjectName').textContent = projectName;
    switchProjectCommentsTab('comments');
    renderProjectComments();
    document.getElementById('projectCommentsModal').classList.add('show');
    fetchProjectComments(projectId);
}

function fetchProjectComments(projectId) {
    return fetch('index.php?action=project_comment_list&project_id=' + encodeURIComponent(projectId))
        .then(r => r.json())
        .then(data => {
            projectCommentsStore[projectId] = (data.comments || []).map(c => ({
                id: c.id,
                text: c.body,
                time: formatCommentTime(c.created_at)
            }));
            if (projectId === currentCommentsProjectId) renderProjectComments();
        })
        .catch(() => { /* comments just won't load this time - modal still works otherwise */ });
}

function closeProjectCommentsModal() {
    document.getElementById('projectCommentsModal').classList.remove('show');
}

function switchProjectCommentsTab(tab) {
    const isComments = tab === 'comments';
    document.getElementById('pcTabComments').classList.toggle('active', isComments);
    document.getElementById('pcTabActivity').classList.toggle('active', !isComments);
    document.getElementById('pcCommentsPane').style.display = isComments ? 'block' : 'none';
    document.getElementById('pcActivityPane').style.display = isComments ? 'none' : 'block';
    document.getElementById('pcCommentBox').style.display = isComments ? 'block' : 'none';
}

function renderProjectComments() {
    const items = projectCommentsStore[currentCommentsProjectId] || [];
    const emptyState = document.getElementById('pcEmptyState');
    const list = document.getElementById('pcCommentsList');

    if (items.length === 0) {
        emptyState.style.display = 'block';
        list.style.display = 'none';
        return;
    }

    emptyState.style.display = 'none';
    list.style.display = 'block';
    list.innerHTML = items.map(c => `
        <div class="td-comment-item">
            <span class="avatar" style="width:26px;height:26px;font-size:12px;">${window.currentUserInitial}</span>
            <div class="td-comment-body">
                <div class="td-comment-meta"><strong>${window.currentUserName}</strong> <span class="td-comment-time">${c.time}</span></div>
                <div class="td-comment-text">${c.text}</div>
            </div>
        </div>
    `).join('');
}

function submitProjectComment() {
    const input = document.getElementById('pcCommentInput');
    const text = input.value.trim();
    if (!text) return;

    const projectId = currentCommentsProjectId;
    const body = new URLSearchParams({ action: 'project_comment_add', project_id: projectId, body: text });
    fetch('index.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
        .then(r => r.json())
        .then(data => {
            if (data.error === 'project_comments_table_missing') {
                Swal.fire({ icon: 'error', title: 'Database update needed', text: 'Project comments need a small database update first - run migration_add_project_comments.sql, then try again.' });
                return;
            }
            if (data.error || !data.comment) {
                Swal.fire({ icon: 'error', title: "Couldn't post comment", text: 'Please try again.' });
                return;
            }
            if (!projectCommentsStore[projectId]) projectCommentsStore[projectId] = [];
            projectCommentsStore[projectId].push({
                id: data.comment.id,
                text: data.comment.body,
                time: formatCommentTime(data.comment.created_at)
            });
            input.value = '';
            renderProjectComments();
        })
        .catch(() => {
            Swal.fire({ icon: 'error', title: 'Network error', text: "Couldn't post comment - please try again." });
        });
}

/* Collapsible "My Projects" list */
function toggleProjectsList() {
    const wrapper = document.getElementById('projectsListWrapper');
    const chevron = document.getElementById('projectsChevron');
    const collapsed = wrapper.style.display === 'none';
    wrapper.style.display = collapsed ? 'block' : 'none';
    chevron.textContent = collapsed ? '⌄' : '›';
}

/* Per-project "..." menu */
function toggleProjectMenu(e, projectId) {
    e.stopPropagation();
    document.querySelectorAll('.project-context-menu.show').forEach(m => {
        if (m.id !== 'projectMenu-' + projectId) m.classList.remove('show');
    });
    if (document.getElementById('projectDropdown')) document.getElementById('projectDropdown').classList.remove('show');
    document.getElementById('projectMenu-' + projectId).classList.toggle('show');
}

function notImplemented(label) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    Swal.fire({ icon: 'info', title: label, text: "isn't wired up yet in this clone - it's shown for visual completeness, matching the real Todoist menu." });
}

function duplicateProject(projectId) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    Swal.fire({
        icon: 'question',
        title: 'Duplicate this project?',
        text: 'Tasks are copied, but sub-task nesting is not preserved in the copy.',
        showCancelButton: true,
        confirmButtonText: 'Duplicate',
        confirmButtonColor: '#e44232'
    }).then((result) => {
        if (!result.isConfirmed) return;
        document.getElementById('duplicateProjectIdInput').value = projectId;
        document.getElementById('duplicateProjectForm').submit();
    });
}

function copyProjectLink(projectId) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    const url = window.location.origin + window.location.pathname + '?project=' + projectId;
    navigator.clipboard.writeText(url);
    Swal.fire({ icon: 'success', title: 'Link copied to clipboard!', timer: 1500, showConfirmButton: false });
}

function exportProjectCsv(projectId) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    window.location.href = 'index.php?project=' + projectId + '&export_csv=1';
}

function archiveProject(projectId) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    Swal.fire({
        icon: 'warning',
        title: 'Archive this project?',
        text: "It will disappear from the sidebar. There's no 'view archived projects' screen yet, so keep that in mind.",
        showCancelButton: true,
        confirmButtonText: 'Archive',
        confirmButtonColor: '#e44232'
    }).then((result) => {
        if (!result.isConfirmed) return;
        document.getElementById('archiveProjectIdInput').value = projectId;
        document.getElementById('archiveProjectForm').submit();
    });
}

// Wraps Swal.fire so a confirmation is NEVER silently skipped. If
// SweetAlert2 didn't load - e.g. the CDN script tag couldn't reach the
// internet, which is common on a local XAMPP/WAMP setup with no outbound
// network access - `Swal` is undefined, and calling `Swal.fire(...)`
// directly would throw and abort the function, which can look like "the
// delete just happens with no popup" if some other code path still runs.
// This falls back to a plain browser confirm() so there's always some
// confirmation before a destructive action runs.
function confirmDestructive(options, onConfirm) {
    if (typeof Swal !== 'undefined' && Swal && typeof Swal.fire === 'function') {
        Swal.fire(options).then((result) => {
            if (result.isConfirmed) onConfirm();
        });
    } else {
        const message = (options.title || 'Are you sure?') + (options.text ? '\n\n' + options.text : '');
        if (window.confirm(message)) onConfirm();
    }
}

function deleteProject(projectId, projectName) {
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    document.getElementById('deleteProjectIdInput').value = projectId;
    document.getElementById('deleteProjectForm').submit();
}

/* Task Detail Popup (2nd popup) */
let currentTaskId = null;
let commentsStore = {}; // { taskId: [ {id, text, time}, ... ] } - hydrated from the server per task, see fetchComments()

// Turns the DB's "2026-07-31 14:32:00" into "Today 14:32" (same wording the
// old client-only version used) or "Jul 30 14:32" for anything not today.
function formatCommentTime(createdAtStr) {
    const d = new Date((createdAtStr || '').replace(' ', 'T'));
    if (isNaN(d)) return createdAtStr || '';
    const now = new Date();
    const isToday = d.toDateString() === now.toDateString();
    const time = d.toTimeString().slice(0, 5);
    return isToday ? ('Today ' + time) : (d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) + ' ' + time);
}

function fetchComments(taskId) {
    return fetch('index.php?action=comment_list&task_id=' + encodeURIComponent(taskId))
        .then(r => r.json())
        .then(data => {
            commentsStore[taskId] = (data.comments || []).map(c => ({
                id: c.id,
                text: c.body,
                time: formatCommentTime(c.created_at)
            }));
            if (taskId === currentTaskId) renderComments();
        })
        .catch(() => { /* comments just won't load this time - modal still works otherwise */ });
}

function openTaskDetail(row) {
    currentTaskId = row.dataset.id;


    document.getElementById('tdTitle').textContent = row.dataset.title || '';

    const desc = row.dataset.description || '';
    const descEl = document.getElementById('tdDescription');
    descEl.textContent = desc;
    descEl.style.display = desc ? 'block' : 'none';

    const project = row.dataset.project || 'Project';
    document.getElementById('tdProjectCrumb').textContent = project;
    document.getElementById('tdProject').textContent = '# ' + project;
    document.getElementById('subtaskProjectLabel').textContent = project;

    document.getElementById('tdDate').textContent = row.dataset.date ? row.dataset.date : '+ Add date';

    let tdPriorityVal = parseInt(row.dataset.priority, 10);
    if (isNaN(tdPriorityVal) || tdPriorityVal < 1 || tdPriorityVal > 4) tdPriorityVal = 4;
    document.getElementById('tdPrioritySelect').value = String(tdPriorityVal);

    document.getElementById('tdInputHours').value = row.dataset.totalHours && row.dataset.totalHours !== '0' ? row.dataset.totalHours : '';
    document.getElementById('tdInputMinutes').value = row.dataset.totalMinutes && row.dataset.totalMinutes !== '0' ? row.dataset.totalMinutes : '';

    // "Added on" (needs migration_add_created_at.sql - falls back gracefully if not run yet)
    if (row.dataset.created) {
        const d = new Date(row.dataset.created.replace(' ', 'T'));
        const formatted = isNaN(d) ? row.dataset.created : d.toLocaleString(undefined, {
            month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
        });
        document.getElementById('tdAddedOn').textContent = 'Added on ' + formatted;
    } else {
        document.getElementById('tdAddedOn').textContent = 'Added date unavailable';
    }

    // Attachment (persisted): show existing file with Edit/Delete, or an "Add attachment" link
    const attachment = row.dataset.attachment || '';
    document.getElementById('tdAttachmentTaskId').value = currentTaskId;
    document.getElementById('tdAttachmentRemoveTaskId').value = currentTaskId;
    if (attachment) {
        document.getElementById('tdAttachmentExisting').style.display = 'flex';
        document.getElementById('tdAddAttachmentLink').style.display = 'none';
        document.getElementById('tdAttachmentLink').href = attachment;
        document.getElementById('tdAttachmentName').textContent = attachment.split('/').pop();
    } else {
        document.getElementById('tdAttachmentExisting').style.display = 'none';
        document.getElementById('tdAddAttachmentLink').style.display = 'inline-block';
    }

    // Breadcrumb: show the immediate parent task, if any
    const breadcrumb = document.getElementById('tdBreadcrumb');
    const parentId = row.dataset.parentId;
    if (parentId) {
        const parentRow = document.querySelector('.task-row[data-id="' + parentId + '"]');
        if (parentRow) {
            const parentChildren = (parentRow.dataset.children || '').split(',').filter(Boolean);
            document.getElementById('tdBreadcrumbTitle').textContent = parentRow.dataset.title;
            document.getElementById('tdBreadcrumbCount').textContent = parentChildren.length;
            breadcrumb.style.display = 'flex';
        } else {
            breadcrumb.style.display = 'none';
        }
    } else {
        breadcrumb.style.display = 'none';
    }

    // Sub-tasks: real children of this task, pulled straight from the DB-rendered rows
    const childIds = (row.dataset.children || '').split(',').filter(Boolean);
    const subtasksHeader = document.getElementById('tdSubtasksHeader');
    const subtasksList = document.getElementById('tdSubtasksList');
    subtasksList.innerHTML = '';

    if (childIds.length > 0) {
        document.getElementById('tdSubtasksCount').textContent = '0/' + childIds.length;
        subtasksHeader.style.display = 'flex';
        childIds.forEach(function (childId) {
            const childRow = document.querySelector('.task-row[data-id="' + childId + '"]');
            if (!childRow) return;
            const item = document.createElement('div');
            item.className = 'td-subtask-item';
            item.innerHTML = '<span class="radio-check" style="width:16px;height:16px;"></span>' +
                '<span class="td-subtask-item-title">' + childRow.dataset.title + '</span>';
            item.onclick = function () { openTaskDetail(childRow); };
            subtasksList.appendChild(item);
        });
    } else {
        subtasksHeader.style.display = 'none';
    }

    // Wire the "Add sub-task" form to save under this task
    document.getElementById('subtaskParentIdInput').value = currentTaskId;

    // Reset sub-task form
    hideSubtaskForm();

    // Render this task's comments - fetched from the server so they survive
    // a page reload (they used to be client-side only and reset every time).
    clearPendingCommentFile();
    renderComments();
    fetchComments(currentTaskId);

    document.getElementById('taskDetailModal').style.display = 'flex';
}

/* Task popup "..." menu */
function toggleTdMoreMenu(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('tdMoreMenu').classList.toggle('show');
}

function duplicateCurrentTask() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    document.getElementById('duplicateTaskIdInput').value = currentTaskId;
    document.getElementById('duplicateTaskForm').submit();
}

function addExtension() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    // Note: this is a placeholder. The real Todoist links to its browser extension;
    // this clone doesn't have one, so there's nothing real to link to here.
    Swal.fire({ icon: 'info', title: 'No browser extension yet', text: "This clone doesn't have a browser extension - in the real Todoist this opens the extension install page." });
}

function copyTaskLink() {
    const url = window.location.origin + window.location.pathname + '?project=<?= (int)$active_project_id ?>&task=' + currentTaskId;
    navigator.clipboard.writeText(url);
    document.getElementById('tdMoreMenu').classList.remove('show');
    Swal.fire({ icon: 'success', title: 'Link copied to clipboard!', timer: 1500, showConfirmButton: false });
}

function addCommentsViaEmail() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    // Note: this is a display-only demo address. Turning it into a real inbox that
    // creates comments from incoming emails would need a mail-receiving service
    // (e.g. a webhook from an email provider) wired up on the backend.
    Swal.fire({ icon: 'info', title: 'Demo only', text: 'Emailing task-' + currentTaskId + '@yourdomain.example would post a comment here once a real inbound-email backend is connected.' });
}

// "Share via WhatsApp" - sends immediately without asking anything first.
// The app doesn't persist a completed/not-completed status anywhere yet, so
// the message is always built as "not completed" - the message itself is
// built server-side (whatsapp_share action below) from the DB, and pushed
// out to every number listed in whatsapp_config.php via the WhatsApp Cloud API.
function shareTaskViaWhatsApp() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    if (!currentTaskId) return;

    fetch('index.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ action: 'whatsapp_share', task_id: currentTaskId, status: 'not_completed' })
    })
        .then(function (r) { return r.json(); })
        .catch(function () { return { error: 'network' }; })
        .then(function (data) {
            if (!data || data.error === 'not_configured') {
                Swal.fire('Not set up yet', 'Add your WhatsApp Cloud API access token and phone number ID to whatsapp_config.php first.', 'info');
                return;
            }
            if (data.error) {
                Swal.fire('Couldn\'t share', 'Something went wrong sending this task.', 'error');
                return;
            }

            const sent = Object.values(data.results || {}).filter(function (r) { return r.ok; }).length;
            const total = Object.keys(data.results || {}).length;

            if (sent === total) {
                Swal.fire('Sent!', 'Task sent via WhatsApp to ' + sent + (sent === 1 ? ' number.' : ' numbers.'), 'success');
            } else {
                Swal.fire('Partially sent', sent + ' of ' + total + ' messages went through - check whatsapp_config.php credentials for the rest.', 'warning');
            }
        });
}

function viewActivity() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    // Note: there's no activity_log table yet, so this is a placeholder.
    // A real version would need a table that records who changed what and when.
    Swal.fire({ icon: 'info', title: 'Not tracked yet', text: 'Activity log needs an activity_log table to record task changes over time.' });
}

function printTask() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    window.print();
}

function deleteCurrentTask() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    document.getElementById('deleteTaskIdInput').value = currentTaskId;
    document.getElementById('deleteTaskForm').submit();
}

/* Task attachment: edit/replace/remove (persists to the database) */
function triggerTdAttachmentReplace() {
    document.getElementById('tdAttachmentFileInput').click();
}

function removeTdAttachment() {
    document.getElementById('tdAttachmentRemoveForm').submit();
}

function openParentTask() {
    const parentId = document.querySelector('.task-row[data-id="' + currentTaskId + '"]')?.dataset.parentId;
    if (!parentId) return;
    const parentRow = document.querySelector('.task-row[data-id="' + parentId + '"]');
    if (parentRow) openTaskDetail(parentRow);
}

function toggleTaskChildren(id, e) {
    e.stopPropagation();
    const wrapper = document.getElementById('children-' + id);
    if (!wrapper) return;
    const collapsed = wrapper.style.display === 'none';
    wrapper.style.display = collapsed ? 'block' : 'none';
    const chevron = document.querySelector('.task-row[data-id="' + id + '"] .task-chevron');
    if (chevron) chevron.textContent = collapsed ? '⌄' : '›';
}

/* Sub-task inline form */
function showSubtaskForm() {
    document.getElementById('btnShowSubtask').style.display = 'none';
    document.getElementById('subtaskCard').style.display = 'block';
    document.getElementById('subtaskTitleInput').focus();
}

function hideSubtaskForm() {
    document.getElementById('subtaskCard').style.display = 'none';
    document.getElementById('btnShowSubtask').style.display = 'inline-block';
    document.getElementById('subtaskTitleInput').value = '';
    document.getElementById('subtaskDateText').textContent = 'Date';
    document.getElementById('subtaskReminderInput').value = '';
    document.getElementById('subtaskInputHours').value = '';
    document.getElementById('subtaskInputMinutes').value = '';
    document.getElementById('subtaskDescriptionInput').value = '';
    document.getElementById('subtaskDueDateInput').value = new Date().toISOString().slice(0, 10);
    document.getElementById('subtaskAttachmentLabel').textContent = 'Attachment';
    document.getElementById('subtaskFileInput').value = '';
}

function toggleSubtaskDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('subtaskDateDropdown').style.display = 'block';
}

function selectSubtaskQuickDate(label, dateValue) {
    document.getElementById('subtaskDateText').textContent = label;
    document.getElementById('subtaskDueDateInput').value = dateValue;
    document.getElementById('subtaskDateDropdown').style.display = 'none';
}

/* Builds the hidden reminder_time value from the plain Hours/Minutes fields.
   Called from validateSubtaskForm() right before the form submits. */
function saveSubtaskReminder() {
    const hrs = parseInt(document.getElementById('subtaskInputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('subtaskInputMinutes').value || "0", 10);
    const result = combineDuration(hrs, mins);
    document.getElementById('subtaskReminderInput').value = result;
    return result;
}

/* Comments (client-side only for now — see note below) */
let pendingCommentFileName = null;

/* Expand the comment box footer (Cancel/Comment buttons) when the user
   starts typing, and collapse it back when they cancel - mirrors real
   Todoist, where the buttons only show up while actively composing. */
function showCommentFooter() {
    const footer = document.getElementById('commentFooter');
    if (footer) footer.style.display = 'flex';
}

function cancelComment() {
    document.getElementById('commentInput').value = '';
    clearPendingCommentFile();
    const footer = document.getElementById('commentFooter');
    if (footer) footer.style.display = 'none';
}

function handleCommentFile(input) {
    if (input.files && input.files[0]) {
        pendingCommentFileName = input.files[0].name;
        document.getElementById('commentPendingFileName').textContent = pendingCommentFileName;
        document.getElementById('commentPendingFile').style.display = 'flex';
    }
}

function clearPendingCommentFile() {
    pendingCommentFileName = null;
    document.getElementById('commentFileInput').value = '';
    document.getElementById('commentPendingFile').style.display = 'none';
}

function renderComments() {
    const list = document.getElementById('commentsList');
    list.innerHTML = '';
    const items = commentsStore[currentTaskId] || [];
    items.forEach((c, idx) => list.appendChild(buildCommentEl(c, idx)));
    document.getElementById('commentsCount').textContent = items.length;
}

function buildCommentEl(c, idx) {
    const wrap = document.createElement('div');
    wrap.className = 'td-comment-item';
    const fileChip = c.file ? ('<div class="td-comment-file-chip">📎 ' + c.file + '</div>') : '';
    wrap.innerHTML = `
        <span class="avatar" style="width:26px;height:26px;font-size:12px;">${window.currentUserInitial}</span>
        <div class="td-comment-body">
            <div class="td-comment-meta">
                <strong>${window.currentUserName}</strong>
                <span class="td-comment-time">${c.time}</span>
                <span class="td-comment-menu-trigger" onclick="toggleCommentMenu(event, ${idx})">•••</span>
                <div class="td-comment-menu" id="commentMenu${idx}">
                    <div class="dropdown-item" onclick="editComment(${idx})">✏️ Edit</div>
                    <div class="dropdown-item" onclick="copyCommentText(${idx})">📋 Copy text</div>
                    <div class="dropdown-item" onclick="copyCommentLink(${idx})">🔗 Copy link to comment</div>
                    <div class="dropdown-item" style="color:#dc4c3e;" onclick="deleteComment(${idx})">🗑️ Delete</div>
                </div>
            </div>
            <div class="td-comment-text" id="commentText${idx}">${c.text}</div>
            ${fileChip}
            <div class="td-comment-edit-box" id="commentEditBox${idx}" style="display:none; margin-top:6px;">
                <textarea id="commentEditInput${idx}" class="td-comment-input" style="width:100%; box-sizing:border-box;" onkeydown="if(event.key==='Enter' && !event.shiftKey){event.preventDefault(); saveCommentEdit(${idx});} if(event.key==='Escape'){cancelCommentEdit(${idx});}"></textarea>
                <div class="footer-buttons" style="display:flex; gap:8px; margin-top:6px;">
                    <button type="button" class="btn-cancel" onclick="cancelCommentEdit(${idx})">Cancel</button>
                    <button type="button" class="btn-red-submit" onclick="saveCommentEdit(${idx})">Save</button>
                </div>
            </div>
        </div>
    `;
    return wrap;
}

function submitComment() {
    const input = document.getElementById('commentInput');
    const text = input.value.trim();
    if (!text) return;

    const body = new URLSearchParams({ action: 'comment_add', task_id: currentTaskId, body: text });
    fetch('index.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
        .then(r => r.json())
        .then(data => {
            if (data.error === 'comments_table_missing') {
                Swal.fire({ icon: 'error', title: 'Database update needed', text: 'Comments need a small database update first - run migration_add_task_comments.sql, then try again.' });
                return;
            }
            if (data.error || !data.comment) {
                Swal.fire({ icon: 'error', title: "Couldn't post comment", text: 'Please try again.' });
                return;
            }
            if (!commentsStore[currentTaskId]) commentsStore[currentTaskId] = [];
            commentsStore[currentTaskId].push({
                id: data.comment.id,
                text: data.comment.body,
                time: formatCommentTime(data.comment.created_at)
            });
            input.value = '';
            clearPendingCommentFile();
            const footer = document.getElementById('commentFooter');
            if (footer) footer.style.display = 'none';
            renderComments();
        })
        .catch(() => {
            Swal.fire({ icon: 'error', title: 'Network error', text: "Couldn't post comment - please try again." });
        });
}

function toggleCommentMenu(e, idx) {
    e.stopPropagation();
    document.querySelectorAll('.td-comment-menu.show').forEach(m => m.classList.remove('show'));
    document.getElementById('commentMenu' + idx).classList.toggle('show');
}

/* Opens the inline edit box for a comment (swaps the static text for a
   textarea pre-filled with the current text) instead of using the browser's
   native prompt() dialog. */
function editComment(idx) {
    document.querySelectorAll('.td-comment-menu.show').forEach(m => m.classList.remove('show'));

    const items = commentsStore[currentTaskId] || [];
    const item = items[idx];
    if (!item) return;

    document.getElementById('commentText' + idx).style.display = 'none';
    const editBox = document.getElementById('commentEditBox' + idx);
    editBox.style.display = 'block';

    const input = document.getElementById('commentEditInput' + idx);
    input.value = item.text;
    input.focus();
    input.setSelectionRange(input.value.length, input.value.length);
}

function cancelCommentEdit(idx) {
    document.getElementById('commentEditBox' + idx).style.display = 'none';
    document.getElementById('commentText' + idx).style.display = '';
}

function saveCommentEdit(idx) {
    const items = commentsStore[currentTaskId] || [];
    const item = items[idx];
    if (!item) return;

    const input = document.getElementById('commentEditInput' + idx);
    const trimmed = input.value.trim();
    if (trimmed === '') return;

    const body = new URLSearchParams({ action: 'comment_edit', comment_id: item.id, body: trimmed });
    fetch('index.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
        .then(r => r.json())
        .then(data => {
            if (data.error) {
                Swal.fire({ icon: 'error', title: "Couldn't save edit", text: 'Please try again.' });
                return;
            }
            item.text = trimmed;
            renderComments();
        })
        .catch(() => {
            Swal.fire({ icon: 'error', title: 'Network error', text: "Couldn't save edit - please try again." });
        });
}

function copyCommentText(idx) {
    const items = commentsStore[currentTaskId] || [];
    navigator.clipboard.writeText(items[idx].text);
}

function copyCommentLink(idx) {
    navigator.clipboard.writeText(window.location.href + '#comment-' + idx);
}

function deleteComment(idx) {
    document.querySelectorAll('.td-comment-menu.show').forEach(m => m.classList.remove('show'));
    const item = commentsStore[currentTaskId][idx];
    const body = new URLSearchParams({ action: 'comment_delete', comment_id: item.id });
    fetch('index.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
        .then(r => r.json())
        .then(data => {
            if (data.error) {
                Swal.fire({ icon: 'error', title: "Couldn't delete comment", text: 'Please try again.' });
                return;
            }
            commentsStore[currentTaskId].splice(idx, 1);
            renderComments();
        })
        .catch(() => {
            Swal.fire({ icon: 'error', title: 'Network error', text: "Couldn't delete comment - please try again." });
        });
}

function toggleComments() {
    const list = document.getElementById('commentsList');
    const chevron = document.getElementById('commentsChevron');
    const collapsed = list.style.display === 'none';
    list.style.display = collapsed ? 'block' : 'none';
    chevron.textContent = collapsed ? '⌄' : '›';
}

/* Sidebar: Date picker */
function toggleTdDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('tdDateDropdown').style.display = 'block';
}

function selectTdQuickDate(label, dateValue) {
    document.getElementById('tdDate').textContent = label;
    document.getElementById('tdDateDropdown').style.display = 'none';
}

/* Sidebar: Time Duration picker */
function saveTdReminder() {
    const hrs = parseInt(document.getElementById('tdInputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('tdInputMinutes').value || "0", 10);
    const result = combineDuration(hrs, mins);

    // Actually save it - this used to only update the on-screen text and
    // never reached the server, so it looked right for a moment but was
    // never stored (and reverted to whatever was actually in the database
    // on the next page load).
    document.getElementById('tdReminderTaskId').value = currentTaskId;
    document.getElementById('tdReminderInput').value = result;
    document.getElementById('tdReminderRemoveInput').value = result === "" ? "1" : "";
    document.getElementById('tdReminderForm').submit();
}

// Actually save the priority - the select used to just sit there with no
// onchange handler, so changing P1-P4 only updated the dropdown itself and
// silently reverted to whatever was in the database on the next page load.
function saveTdPriority() {
    document.getElementById('tdPriorityTaskId').value = currentTaskId;
    document.getElementById('tdPriorityInput').value = document.getElementById('tdPrioritySelect').value;
    document.getElementById('tdPriorityForm').submit();
}

/* Task Modal Functions */
function openModal(id) {
    document.getElementById(id).style.display = 'flex';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
    closeAllDropdowns();
}

function closeAllDropdowns() {
    if (document.getElementById('datePickerDropdown')) document.getElementById('datePickerDropdown').style.display = 'none';
    if (document.getElementById('inlineDatePickerDropdown')) document.getElementById('inlineDatePickerDropdown').style.display = 'none';
    if (document.getElementById('inlineProjectPickerDropdown')) document.getElementById('inlineProjectPickerDropdown').style.display = 'none';
    if (document.getElementById('tdDateDropdown')) document.getElementById('tdDateDropdown').style.display = 'none';
    if (document.getElementById('subtaskDateDropdown')) document.getElementById('subtaskDateDropdown').style.display = 'none';
    document.querySelectorAll('.td-comment-menu.show').forEach(m => m.classList.remove('show'));
    if (document.getElementById('tdMoreMenu')) document.getElementById('tdMoreMenu').classList.remove('show');
    document.querySelectorAll('.project-context-menu.show').forEach(m => m.classList.remove('show'));
    if (document.getElementById('projectDropdown')) document.getElementById('projectDropdown').classList.remove('show');
}

/* Inline Handlers */
function toggleInlineDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    const dropdown = document.getElementById('inlineDatePickerDropdown');
    dropdown.style.display = 'block';
}

function toggleInlineProjectPicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    const dropdown = document.getElementById('inlineProjectPickerDropdown');
    dropdown.style.display = 'block';
}

function selectInlineProject(projectId, projectName) {
    document.getElementById('inlineSelectedProjectText').textContent = projectName;
    document.getElementById('inlineProjectInput').value = projectId;
    document.getElementById('inlineProjectPickerDropdown').style.display = 'none';
}

function selectInlineQuickDate(label, dateValue) {
    document.getElementById('inlineSelectedDateText').textContent = label;
    document.getElementById('inlineDueDateInput').value = dateValue;
    document.getElementById('inlineDatePickerDropdown').style.display = 'none';
}

function selectInlineCustomDate(dateValue) {
    if (dateValue) {
        document.getElementById('inlineSelectedDateText').textContent = dateValue;
        document.getElementById('inlineDueDateInput').value = dateValue;
        document.getElementById('inlineDatePickerDropdown').style.display = 'none';
    }
}

function triggerInlineFileInput() {
    document.getElementById('inlineFileInput').click();
}

function updateInlineFileName(input) {
    if (input.files && input.files[0]) {
        document.getElementById('inlineAttachmentLabel').textContent = input.files[0].name;
    }
}

function triggerSubtaskFileInput() {
    document.getElementById('subtaskFileInput').click();
}

function updateSubtaskFileName(input) {
    if (input.files && input.files[0]) {
        document.getElementById('subtaskAttachmentLabel').textContent = input.files[0].name;
    }
}

/* Builds the hidden reminder_time value from the plain Hours/Minutes fields.
   Called from validateInlineTaskForm() right before the form submits. */
function saveInlineReminder() {
    const hrs = parseInt(document.getElementById('inlineInputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('inlineInputMinutes').value || "0", 10);
    const result = combineDuration(hrs, mins);
    document.getElementById('inlineReminderInput').value = result;
    return result;
}

/* Modal Handlers */
function toggleDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    const dropdown = document.getElementById('datePickerDropdown');
    dropdown.style.display = 'block';
}

function selectQuickDate(label, dateValue) {
    document.getElementById('selectedDateText').textContent = label;
    document.getElementById('dueDateInput').value = dateValue;
    document.getElementById('datePickerDropdown').style.display = 'none';
}

function selectCustomDate(dateValue) {
    if (dateValue) {
        document.getElementById('selectedDateText').textContent = dateValue;
        document.getElementById('dueDateInput').value = dateValue;
        document.getElementById('datePickerDropdown').style.display = 'none';
    }
}

function triggerFileInput() {
    document.getElementById('modalFileInput').click();
}

function updateFileName(input) {
    if (input.files && input.files[0]) {
        document.getElementById('attachmentLabel').textContent = input.files[0].name;
    }
}

/* Builds the hidden reminder_time value from the plain Hours/Minutes fields.
   Called from validateAddTaskForm() right before the form submits. */
function saveReminder() {
    const hrs = parseInt(document.getElementById('inputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('inputMinutes').value || "0", 10);
    const result = combineDuration(hrs, mins);
    document.getElementById('reminderTimeInput').value = result;
    return result;
}

/* Combines hrs/mins inputs into the "X hrs Y mins" style string the
   server-side parser expects; returns "" when both are empty/zero. */
function combineDuration(hrs, mins) {
    hrs = isNaN(hrs) ? 0 : hrs;
    mins = isNaN(mins) ? 0 : mins;
    // Hours have no upper limit - any number of digits the person types is
    // kept as-is. Minutes still can't go negative or above 59.
    hrs = Math.max(0, hrs);
    mins = Math.min(59, Math.max(0, mins));
    if (hrs > 0 && mins > 0) return `${hrs} hrs ${mins} mins`;
    if (hrs > 0) return `${hrs} hrs`;
    if (mins > 0) return `${mins} mins`;
    return '';
}

/* Keeps a Time Duration field from going negative or (for minutes) above 59
   as the person types. Hours have no max attribute, so they're left
   untouched here and can be any number of digits. */
function clampReminderInput(el) {
    if (el.value === '') return;
    let v = parseInt(el.value, 10);
    if (isNaN(v)) { el.value = ''; return; }
    const max = parseInt(el.getAttribute('max'), 10);
    const min = parseInt(el.getAttribute('min'), 10) || 0;
    if (!isNaN(max) && v > max) v = max;
    if (v < min) v = min;
    el.value = v;
}

/* Validation: build the reminder_time value from the Hours/Minutes fields,
   and block "Add task" submissions until at least one of them is set. */
function validateAddTaskForm() {
    const result = saveReminder();
    if (!result) {
        document.getElementById('reminderErrorText').style.display = 'block';
        return false;
    }
    document.getElementById('reminderErrorText').style.display = 'none';
    return true;
}

function validateInlineTaskForm() {
    const result = saveInlineReminder();
    if (!result) {
        document.getElementById('inlineReminderErrorText').style.display = 'block';
        return false;
    }
    document.getElementById('inlineReminderErrorText').style.display = 'none';
    return true;
}

function validateSubtaskForm() {
    const result = saveSubtaskReminder();
    if (!result) {
        document.getElementById('subtaskReminderErrorText').style.display = 'block';
        return false;
    }
    document.getElementById('subtaskReminderErrorText').style.display = 'none';
    return true;
}

/* Global Listener to dismiss popups without closing when typing in inputs */
window.addEventListener('click', function(e) {
    if (e.target.closest('.date-picker-wrapper') || 
        e.target.closest('.project-picker-wrapper') ||
        e.target.closest('.user-info') ||
        e.target.closest('.project-actions') ||
        e.target.closest('.dropdown-menu')) {
        return;
    }
    
    closeAllDropdowns();
    const accountDropdown = document.getElementById('accountDropdown');
    if (accountDropdown) {
        accountDropdown.classList.remove('show');
    }
});

/* Click on the dimmed backdrop (outside the modal card) to close it - Add
   project / Edit project / Project comments used to have no way to close
   except the X or Cancel button, so clicking anywhere else just sat there. */
document.querySelectorAll('.modal-overlay').forEach(function (overlay) {
    overlay.addEventListener('mousedown', function (e) {
        if (e.target === overlay) {
            overlay.classList.remove('show');
        }
    });
});

<?php if ($active_task_id): ?>
/* Reopen this task's popup after redirecting back from an add-task/sub-task form */
window.addEventListener('DOMContentLoaded', function () {
    const row = document.querySelector('.task-row[data-id="<?= (int)$active_task_id ?>"]');
    if (row) openTaskDetail(row);
});
<?php endif; ?>

<?php if (($_GET['needs_migration'] ?? '') === 'project_description_order'): ?>
/* The project was still added, but "Add project above/below" can't place it
   next to the reference project until the sort_order column exists. */
window.addEventListener('DOMContentLoaded', function () {
    Swal.fire({
        icon: 'info',
        title: 'Database update needed',
        text: 'Project added, but "Add above/below" placement needs a small database update first - run migration_add_project_description_order.sql, then try again.'
    });
});
<?php endif; ?>
</script>
</body>
</html>