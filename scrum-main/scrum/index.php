<?php
require_once __DIR__ . '/config.php';

$legacyPages = [
    'login.php' => 'login', 'register.php' => 'register', 'logout.php' => 'logout',
    'projects.php' => 'dashboard', 'project.php' => 'project',
    'sprint.php' => 'project', 'task.php' => 'task',
];
$scriptName = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
$page = $_GET['page'] ?? ($legacyPages[$scriptName] ?? 'home');
$routes = ['home', 'login', 'register', 'logout', 'dashboard', 'project', 'task'];
if (!in_array($page, $routes, true)) {
    $page = 'home';
}

function app_url(string $page, array $params = []): string {
    return 'index.php?' . http_build_query(['page' => $page] + $params);
}

function post_value(string $key, string $fallback = ''): string {
    return trim((string)($_POST[$key] ?? $fallback));
}

function require_role(PDO $pdo, int $projectId, int $userId, array $allowed): string {
    $role = membership($pdo, $projectId, $userId);
    if (!$role || !in_array($role, $allowed, true)) {
        http_response_code(403);
        throw new RuntimeException('You do not have permission to perform this action.');
    }
    return $role;
}

function page_header(string $title, ?array $user, ?array $notice): void {
    ?><!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= h($title) ?> · ASTAT SCRUM</title>
        <link rel="stylesheet" href="app.css">
    </head>
    <body>
    <header class="topbar">
        <a class="brand" href="<?= $user ? h(app_url('dashboard')) : h(app_url('login')) ?>"><span class="brand-mark">A</span><span>ASTAT<span class="brand-light">SCRUM</span></span></a>
        <div class="topbar-right">
            <?php if ($user): ?>
                <span class="user-name"><?= h($user['name']) ?></span>
                <form method="post" action="<?= h(app_url('logout')) ?>" class="inline-form">
                    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                    <button class="button button-quiet" type="submit">Sign out</button>
                </form>
            <?php else: ?>
                <a class="button button-quiet" href="<?= h(app_url('login')) ?>">Sign in</a>
                <a class="button button-primary" href="<?= h(app_url('register')) ?>">Create account</a>
            <?php endif; ?>
        </div>
    </header>
    <main class="shell">
        <?php if ($notice): ?><div class="notice notice-<?= h($notice['type']) ?>"><?= h($notice['message']) ?></div><?php endif; ?>
    <?php
}

function page_footer(): void {
    ?></main><footer class="footer">ASTAT SCRUM <span>·</span> Plan clearly. Ship together.</footer></body></html><?php
}

$user = current_user();
$notice = flash();
$fatalMessage = '';

try {
    if ($page === 'home') {
        redirect_to($user ? app_url('dashboard') : app_url('login'));
    }

    if ($page === 'login' && $user) {
        redirect_to(app_url('dashboard'));
    }
    if ($page === 'register' && $user) {
        redirect_to(app_url('dashboard'));
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $providedToken = (string)($_POST['csrf'] ?? '');
        if (!$providedToken || !hash_equals(csrf_token(), $providedToken)) {
            http_response_code(400);
            throw new RuntimeException('This form expired. Please reload the page and try again.');
        }

        $action = (string)($_POST['action'] ?? $page);
        if ($action === 'login') {
            $email = strtolower(post_value('email'));
            $statement = $pdo->prepare('SELECT id,name,email,password FROM users WHERE email=?');
            $statement->execute([$email]);
            $account = $statement->fetch();
            if (!$account || !password_verify((string)($_POST['password'] ?? ''), $account['password'])) {
                flash('Email or password is incorrect.', 'error');
                redirect_to(app_url('login'));
            }
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$account['id'], 'name' => $account['name']];
            flash('Welcome back, ' . $account['name'] . '.', 'success');
            redirect_to(app_url('dashboard'));
        }

        if ($action === 'register') {
            $name = post_value('name');
            $email = strtolower(post_value('email'));
            $password = (string)($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
                flash('Enter a name, a valid email, and a password of at least 8 characters.', 'error');
                redirect_to(app_url('register'));
            }
            $statement = $pdo->prepare('INSERT INTO users(name,email,password) VALUES(?,?,?)');
            try {
                $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            } catch (PDOException $error) {
                if (str_contains(strtolower($error->getMessage()), 'unique')) {
                    flash('An account with that email already exists. Sign in instead.', 'error');
                    redirect_to(app_url('login'));
                }
                throw $error;
            }
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$pdo->lastInsertId(), 'name' => $name];
            flash('Your account is ready. Create a project to get started.', 'success');
            redirect_to(app_url('dashboard'));
        }

        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            flash('You have signed out.', 'info');
            redirect_to(app_url('login'));
        }

        $user = require_user();
        $userId = (int)$user['id'];

        if ($action === 'create_project') {
            $name = post_value('name');
            $description = post_value('description');
            $role = (string)($_POST['role'] ?? 'product_owner');
            if ($name === '' || !in_array($role, ['product_owner', 'scrum_master', 'member'], true)) {
                flash('Enter a project name and choose a valid role.', 'error');
                redirect_to(app_url('dashboard'));
            }
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO projects(name,description,owner_id) VALUES(?,?,?)')->execute([$name, $description, $userId]);
            $projectId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO project_members(project_id,user_id,role) VALUES(?,?,?)')->execute([$projectId, $userId, $role]);
            $pdo->commit();
            redirect_to(app_url('project', ['id' => $projectId]));
        }

        $projectId = (int)($_POST['project_id'] ?? 0);
        if (in_array($action, ['add_member', 'add_task', 'set_priority', 'delete_task', 'create_sprint', 'add_to_sprint', 'sprint_status'], true)) {
            $role = membership($pdo, $projectId, $userId);
            if (!$role) {
                throw new RuntimeException('Project not found.');
            }
            if ($action === 'add_member') {
                require_role($pdo, $projectId, $userId, ['product_owner']);
                $email = strtolower(post_value('email'));
                $memberRole = (string)($_POST['role'] ?? 'member');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($memberRole, ['product_owner','scrum_master','member'], true)) {
                    flash('Enter a valid email and choose a project role.', 'error');
                } else {
                    $findMember = $pdo->prepare('SELECT id FROM users WHERE email=?');
                    $findMember->execute([$email]);
                    $memberId = $findMember->fetchColumn();
                    if (!$memberId) {
                        flash('That person needs to create an account before you can add them.', 'error');
                    } else {
                        try {
                            $pdo->prepare('INSERT INTO project_members(project_id,user_id,role) VALUES(?,?,?)')
                                ->execute([$projectId, (int)$memberId, $memberRole]);
                            flash('Team member added.', 'success');
                        } catch (PDOException $error) {
                            if (str_contains(strtolower($error->getMessage()), 'unique')) {
                                flash('That person is already on this project.', 'error');
                            } else {
                                throw $error;
                            }
                        }
                    }
                }
                redirect_to(app_url('project', ['id' => $projectId]));
            }
            if ($action === 'add_task') {
                require_role($pdo, $projectId, $userId, ['product_owner']);
                $title = post_value('title');
                $priority = (int)($_POST['priority'] ?? 2);
                $points = (int)($_POST['points'] ?? 1);
                if ($title === '' || !in_array($priority, [1,2,3,4], true) || !in_array($points, [1,2,3,5,8,13,21], true)) {
                    flash('Enter a task title and valid priority and story points.', 'error');
                } else {
                    $pdo->prepare('INSERT INTO tasks(project_id,title,description,priority,points,created_by) VALUES(?,?,?,?,?,?)')
                        ->execute([$projectId, $title, post_value('description'), $priority, $points, $userId]);
                    flash('Task added to the backlog.', 'success');
                }
                redirect_to(app_url('project', ['id' => $projectId]));
            }
            if ($action === 'set_priority' || $action === 'delete_task') {
                require_role($pdo, $projectId, $userId, ['product_owner']);
                $taskId = (int)($_POST['task_id'] ?? 0);
                if ($action === 'set_priority') {
                    $priority = (int)($_POST['priority'] ?? 2);
                    if (!in_array($priority, [1,2,3,4], true)) {
                        throw new RuntimeException('Invalid task priority.');
                    }
                    $pdo->prepare('UPDATE tasks SET priority=? WHERE id=? AND project_id=? AND sprint_id IS NULL')->execute([$priority, $taskId, $projectId]);
                } else {
                    $pdo->prepare('DELETE FROM tasks WHERE id=? AND project_id=? AND sprint_id IS NULL')->execute([$taskId, $projectId]);
                }
                redirect_to(app_url('project', ['id' => $projectId]));
            }
            if ($action === 'create_sprint') {
                require_role($pdo, $projectId, $userId, ['scrum_master']);
                $name = post_value('name');
                $start = post_value('start_date');
                $end = post_value('end_date');
                $capacity = (int)($_POST['capacity'] ?? 0);
                if ($name === '' || !$start || !$end || $end < $start || $capacity < 1) {
                    flash('Enter a sprint name, valid dates, and capacity above zero.', 'error');
                } else {
                    $pdo->prepare('INSERT INTO sprints(project_id,name,goal,start_date,end_date,capacity) VALUES(?,?,?,?,?,?)')
                        ->execute([$projectId, $name, post_value('goal'), $start, $end, $capacity]);
                    flash('Sprint created.', 'success');
                }
                redirect_to(app_url('project', ['id' => $projectId]));
            }
            if ($action === 'add_to_sprint') {
                require_role($pdo, $projectId, $userId, ['scrum_master']);
                $sprintId = (int)($_POST['sprint_id'] ?? 0);
                $taskId = (int)($_POST['task_id'] ?? 0);
                $sprintQuery = $pdo->prepare('SELECT capacity FROM sprints WHERE id=? AND project_id=? AND status="planned"');
                $sprintQuery->execute([$sprintId, $projectId]);
                $capacity = $sprintQuery->fetchColumn();
                $taskQuery = $pdo->prepare('SELECT points FROM tasks WHERE id=? AND project_id=? AND sprint_id IS NULL');
                $taskQuery->execute([$taskId, $projectId]);
                $points = $taskQuery->fetchColumn();
                if ($capacity === false || $points === false) {
                    flash('Choose a planned sprint and a backlog task.', 'error');
                } else {
                    $used = $pdo->prepare('SELECT COALESCE(SUM(points),0) FROM tasks WHERE sprint_id=?');
                    $used->execute([$sprintId]);
                    if ((int)$used->fetchColumn() + (int)$points > (int)$capacity) {
                        flash('That task exceeds the remaining sprint capacity.', 'error');
                    } else {
                        $pdo->prepare('UPDATE tasks SET sprint_id=?,status="todo" WHERE id=?')->execute([$sprintId, $taskId]);
                        flash('Task added to sprint.', 'success');
                    }
                }
                redirect_to(app_url('project', ['id' => $projectId]));
            }
            if ($action === 'sprint_status') {
                require_role($pdo, $projectId, $userId, ['scrum_master']);
                $sprintId = (int)($_POST['sprint_id'] ?? 0);
                $next = (string)($_POST['next_status'] ?? '');
                if ($next === 'active') {
                    $active = $pdo->prepare('SELECT COUNT(*) FROM sprints WHERE project_id=? AND status="active"');
                    $active->execute([$projectId]);
                    if ((int)$active->fetchColumn() > 0) {
                        flash('Close the current active sprint before starting another.', 'error');
                    } else {
                        $pdo->prepare('UPDATE sprints SET status="active" WHERE id=? AND project_id=? AND status="planned"')->execute([$sprintId, $projectId]);
                        flash('Sprint started.', 'success');
                    }
                } elseif ($next === 'closed') {
                    $pdo->beginTransaction();
                    $pdo->prepare('UPDATE sprints SET status="closed",final_points=(SELECT COALESCE(SUM(points),0) FROM tasks WHERE sprint_id=? AND status="done") WHERE id=? AND project_id=? AND status="active"')
                        ->execute([$sprintId, $sprintId, $projectId]);
                    $pdo->prepare('UPDATE tasks SET sprint_id=NULL,status="todo",assignee_id=NULL,done_at=NULL WHERE sprint_id=? AND status<>"done"')->execute([$sprintId]);
                    $pdo->commit();
                    flash('Sprint closed. Incomplete work returned to the backlog.', 'success');
                }
                redirect_to(app_url('project', ['id' => $projectId]));
            }
        }

        if (in_array($action, ['task_status', 'take_task', 'add_comment', 'log_time', 'edit_task'], true)) {
            $taskId = (int)($_POST['task_id'] ?? 0);
            $taskQuery = $pdo->prepare('SELECT t.*,s.status AS sprint_status FROM tasks t LEFT JOIN sprints s ON s.id=t.sprint_id WHERE t.id=?');
            $taskQuery->execute([$taskId]);
            $task = $taskQuery->fetch();
            if (!$task || !membership($pdo, (int)$task['project_id'], $userId)) {
                throw new RuntimeException('Task not found.');
            }
            $projectId = (int)$task['project_id'];
            $role = membership($pdo, $projectId, $userId);
            if ($action === 'add_comment') {
                $body = post_value('body');
                if ($body !== '') {
                    $pdo->prepare('INSERT INTO comments(task_id,user_id,body) VALUES(?,?,?)')->execute([$taskId, $userId, $body]);
                    flash('Comment added.', 'success');
                }
            } elseif ($action === 'take_task') {
                if ($role !== 'member' || $task['sprint_status'] !== 'active' || $task['assignee_id']) {
                    throw new RuntimeException('This task cannot be claimed.');
                }
                $pdo->prepare('UPDATE tasks SET assignee_id=? WHERE id=? AND assignee_id IS NULL')->execute([$userId, $taskId]);
                flash('Task assigned to you.', 'success');
            } elseif ($action === 'task_status') {
                $next = (string)($_POST['status'] ?? '');
                if (!in_array($next, ['todo','in_progress','review','done'], true)
                    || $task['sprint_status'] !== 'active'
                    || !($role === 'scrum_master' || (int)$task['assignee_id'] === $userId)) {
                    throw new RuntimeException('You cannot change this task status.');
                }
                $pdo->prepare('UPDATE tasks SET status=?,done_at=? WHERE id=?')
                    ->execute([$next, $next === 'done' ? date('Y-m-d H:i:s') : null, $taskId]);
                flash('Task status updated.', 'success');
            } elseif ($action === 'log_time') {
                $minutes = (int)($_POST['minutes'] ?? 0);
                if ($minutes < 1 || $minutes > 1440 || (int)$task['assignee_id'] !== $userId || $task['sprint_status'] !== 'active') {
                    throw new RuntimeException('Enter 1 to 1440 minutes on a task assigned to you in an active sprint.');
                }
                $pdo->prepare('UPDATE tasks SET spent_minutes=spent_minutes+? WHERE id=?')->execute([$minutes, $taskId]);
                flash('Time recorded.', 'success');
            } elseif ($action === 'edit_task') {
                if ($role !== 'product_owner') {
                    throw new RuntimeException('Only the product owner can edit task details.');
                }
                $title = post_value('title');
                $points = (int)($_POST['points'] ?? 1);
                $priority = (int)($_POST['priority'] ?? 2);
                if ($title === '' || !in_array($points, [1,2,3,5,8,13,21], true) || !in_array($priority, [1,2,3,4], true)) {
                    throw new RuntimeException('Enter a title and valid priority and story points.');
                }
                $pdo->prepare('UPDATE tasks SET title=?,description=?,points=?,priority=? WHERE id=?')
                    ->execute([$title, post_value('description'), $points, $priority, $taskId]);
                flash('Task updated.', 'success');
            }
            redirect_to(app_url('task', ['id' => $taskId]));
        }
    }

    if (in_array($page, ['dashboard', 'project', 'task'], true)) {
        $user = require_user();
    }

    $projects = [];
    $project = null;
    $role = null;
    $sprints = [];
    $tasks = [];
    $team = [];
    $task = null;
    $comments = [];

    if ($page === 'dashboard') {
        $statement = $pdo->prepare('SELECT p.*,pm.role,(SELECT COUNT(*) FROM project_members WHERE project_id=p.id) AS members,(SELECT COUNT(*) FROM tasks WHERE project_id=p.id) AS task_count FROM projects p JOIN project_members pm ON pm.project_id=p.id WHERE pm.user_id=? ORDER BY p.id DESC');
        $statement->execute([(int)$user['id']]);
        $projects = $statement->fetchAll();
    } elseif ($page === 'project') {
        $projectId = (int)($_GET['id'] ?? 0);
        $role = membership($pdo, $projectId, (int)$user['id']);
        $statement = $pdo->prepare('SELECT * FROM projects WHERE id=?');
        $statement->execute([$projectId]);
        $project = $statement->fetch();
        if (!$project || !$role) {
            http_response_code(404);
            throw new RuntimeException('Project not found.');
        }
        $statement = $pdo->prepare('SELECT * FROM sprints WHERE project_id=? ORDER BY id DESC');
        $statement->execute([$projectId]);
        $sprints = $statement->fetchAll();
        $statement = $pdo->prepare('SELECT * FROM tasks WHERE project_id=? ORDER BY priority DESC,id');
        $statement->execute([$projectId]);
        $tasks = $statement->fetchAll();
        $statement = $pdo->prepare('SELECT u.name,u.email,pm.role FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE pm.project_id=? ORDER BY pm.id');
        $statement->execute([$projectId]);
        $team = $statement->fetchAll();
    } elseif ($page === 'task') {
        $taskId = (int)($_GET['id'] ?? 0);
        $statement = $pdo->prepare('SELECT t.*,p.name AS project_name,s.name AS sprint_name,s.status AS sprint_status FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN sprints s ON s.id=t.sprint_id WHERE t.id=?');
        $statement->execute([$taskId]);
        $task = $statement->fetch();
        if (!$task || !membership($pdo, (int)$task['project_id'], (int)$user['id'])) {
            http_response_code(404);
            throw new RuntimeException('Task not found.');
        }
        $role = membership($pdo, (int)$task['project_id'], (int)$user['id']);
        $statement = $pdo->prepare('SELECT c.*,u.name FROM comments c JOIN users u ON u.id=c.user_id WHERE c.task_id=? ORDER BY c.id');
        $statement->execute([$taskId]);
        $comments = $statement->fetchAll();
    }
} catch (Throwable $error) {
    error_log('Request failed (' . ($_SERVER['REQUEST_URI'] ?? '/') . '): ' . $error->getMessage());
    if (http_response_code() < 400) {
        http_response_code(500);
    }
    $fatalMessage = $error->getMessage();
}

if ($fatalMessage !== '') {
    page_header('Something went wrong', $user, null);
    ?><section class="panel narrow"><p class="eyebrow">REQUEST COULD NOT BE COMPLETED</p><h1>We couldn’t load this page.</h1><p class="muted">Please return to your projects and try again.</p><a class="button button-primary" href="<?= h(app_url(current_user() ? 'dashboard' : 'login')) ?>">Continue</a></section><?php
    page_footer();
    exit;
}

if ($page === 'login' || $page === 'register') {
    page_header($page === 'login' ? 'Sign in' : 'Create account', null, $notice);
    ?>
    <section class="auth-layout">
        <div class="auth-copy"><p class="eyebrow">A CLEARER WAY TO SHIP</p><h1>Make good work<br><span>move forward.</span></h1><p class="muted">Plan work together, keep the backlog clear, and see sprint progress without the noise.</p><div class="feature-list"><span>◈ Projects and backlogs</span><span>◈ Sprint planning and capacity</span><span>◈ Tasks, comments, and time tracking</span></div></div>
        <div class="panel auth-panel">
            <p class="eyebrow"><?= $page === 'login' ? 'WELCOME BACK' : 'GET STARTED' ?></p>
            <h2><?= $page === 'login' ? 'Sign in to your workspace' : 'Create your account' ?></h2>
            <form method="post" action="<?= h(app_url($page)) ?>" class="stack">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="<?= h($page) ?>">
                <?php if ($page === 'register'): ?><label>Your name<input name="name" autocomplete="name" required maxlength="100"></label><?php endif; ?>
                <label>Email<input type="email" name="email" autocomplete="email" required></label>
                <label>Password<input type="password" name="password" autocomplete="<?= $page === 'login' ? 'current-password' : 'new-password' ?>" required <?= $page === 'register' ? 'minlength="8"' : '' ?>></label>
                <button class="button button-primary button-full" type="submit"><?= $page === 'login' ? 'Sign in' : 'Create account' ?></button>
            </form>
            <p class="auth-switch"><?= $page === 'login' ? 'New here?' : 'Already have an account?' ?> <a href="<?= h(app_url($page === 'login' ? 'register' : 'login')) ?>"><?= $page === 'login' ? 'Create an account' : 'Sign in' ?></a></p>
            <?php if ($page === 'login'): ?>
                <details class="demo-logins"><summary>Open a demo workspace</summary><p>Product owner: <code>owner@example.com</code> / <code>DemoOwner2026!</code></p><p>Scrum master: <code>master@example.com</code> / <code>DemoMaster2026!</code></p><p>Team member: <code>member@example.com</code> / <code>DemoMember2026!</code></p></details>
            <?php endif; ?>
        </div>
    </section>
    <?php
    page_footer();
    exit;
}

page_header(match ($page) { 'dashboard' => 'Projects', 'project' => $project['name'] ?? 'Project', 'task' => $task['title'] ?? 'Task', default => 'ASTAT SCRUM' }, $user, $notice);

if ($page === 'dashboard'):
    ?>
    <div class="page-heading"><div><p class="eyebrow">YOUR WORKSPACE</p><h1>Projects</h1><p class="muted">Pick up where your team left off.</p></div><span class="count-pill"><?= count($projects) ?> projects</span></div>
    <?php if ($projects): ?><section class="project-grid"><?php foreach ($projects as $item): ?><a class="project-card" href="<?= h(app_url('project', ['id' => $item['id']])) ?>"><div class="project-card-top"><span class="project-icon">◈</span><span class="role-tag"><?= h(str_replace('_', ' ', $item['role'])) ?></span></div><h2><?= h($item['name']) ?></h2><p class="muted"><?= h($item['description'] ?: 'No project description yet.') ?></p><div class="project-meta"><span><?= (int)$item['members'] ?> people</span><span><?= (int)$item['task_count'] ?> tasks</span></div></a><?php endforeach; ?></section><?php else: ?><section class="empty-state"><span class="empty-icon">◈</span><h2>Your first project starts here</h2><p class="muted">Create a workspace, add backlog items, and start a sprint with your team.</p></section><?php endif; ?>
    <section class="panel create-panel"><div><p class="eyebrow">START SOMETHING NEW</p><h2>Create a project</h2><p class="muted">Choose your role for this project. You can invite the rest of the team from the project settings.</p></div><form method="post" action="<?= h(app_url('dashboard')) ?>" class="project-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="create_project"><label>Project name<input name="name" required maxlength="150" placeholder="e.g. Website relaunch"></label><label>Description<input name="description" maxlength="500" placeholder="What is your team building?"></label><label>Your role<select name="role"><option value="product_owner">Product owner</option><option value="scrum_master">Scrum master</option><option value="member">Team member</option></select></label><button class="button button-primary" type="submit">Create project</button></form></section>
    <?php
elseif ($page === 'project'):
    $projectId = (int)$project['id'];
    $backlog = array_values(array_filter($tasks, static fn($t) => $t['sprint_id'] === null));
    ?>
    <div class="breadcrumb"><a href="<?= h(app_url('dashboard')) ?>">Projects</a><span>/</span><?= h($project['name']) ?></div>
    <div class="page-heading"><div><p class="eyebrow"><?= h(strtoupper(str_replace('_', ' ', $role))) ?> · PROJECT</p><h1><?= h($project['name']) ?></h1><p class="muted"><?= h($project['description'] ?: 'Keep the team aligned and moving.') ?></p></div><span class="count-pill"><?= count($tasks) ?> tasks</span></div>
    <section class="panel"><div class="section-heading"><div><p class="eyebrow">ITERATION PLAN</p><h2>Sprints</h2></div><?php if ($role === 'scrum_master'): ?><span class="role-tag">Scrum master controls sprint planning</span><?php endif; ?></div>
        <?php if (!$sprints): ?><p class="muted">No sprints yet. Create one below to plan the team’s next iteration.</p><?php endif; ?>
        <?php foreach ($sprints as $sprint): $sprintTasks = array_values(array_filter($tasks, static fn($t) => (int)$t['sprint_id'] === (int)$sprint['id'])); $usedPoints = array_sum(array_map(static fn($t) => (int)$t['points'], $sprintTasks)); ?>
            <article class="sprint-card"><div class="sprint-head"><div><span class="status status-<?= h($sprint['status']) ?>"><?= h($sprint['status']) ?></span><h3><?= h($sprint['name']) ?></h3><p class="muted"><?= h($sprint['goal']) ?> · <?= h($sprint['start_date']) ?> to <?= h($sprint['end_date']) ?></p></div><div class="capacity"><strong><?= $usedPoints ?></strong><span>/ <?= (int)$sprint['capacity'] ?> points</span></div></div>
                <?php if ($sprintTasks): ?><div class="task-list"><?php foreach ($sprintTasks as $sprintTask): ?><a class="task-row" href="<?= h(app_url('task', ['id' => $sprintTask['id']])) ?>"><span class="task-priority priority-<?= (int)$sprintTask['priority'] ?>"></span><span class="task-title"><?= h($sprintTask['title']) ?></span><span class="status status-<?= h($sprintTask['status']) ?>"><?= h(str_replace('_', ' ', $sprintTask['status'])) ?></span><span class="points"><?= (int)$sprintTask['points'] ?> pts</span></a><?php endforeach; ?></div><?php else: ?><p class="muted">No work assigned to this sprint yet.</p><?php endif; ?>
                <?php if ($role === 'scrum_master' && $sprint['status'] !== 'closed'): ?><div class="sprint-actions"><?php if ($sprint['status'] === 'planned'): ?><form method="post" action="<?= h(app_url('project', ['id' => $projectId])) ?>"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="sprint_status"><input type="hidden" name="project_id" value="<?= $projectId ?>"><input type="hidden" name="sprint_id" value="<?= (int)$sprint['id'] ?>"><input type="hidden" name="next_status" value="active"><button class="button button-primary button-small">Start sprint</button></form><?php else: ?><form method="post" action="<?= h(app_url('project', ['id' => $projectId])) ?>"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="sprint_status"><input type="hidden" name="project_id" value="<?= $projectId ?>"><input type="hidden" name="sprint_id" value="<?= (int)$sprint['id'] ?>"><input type="hidden" name="next_status" value="closed"><button class="button button-quiet button-small">Close sprint</button></form><?php endif; ?></div><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
    <div class="two-column">
        <section class="panel"><div class="section-heading"><div><p class="eyebrow">PRODUCT BACKLOG</p><h2>Unplanned work</h2></div><span class="count-pill"><?= count($backlog) ?></span></div>
            <?php if ($backlog): ?><div class="task-list"><?php foreach ($backlog as $backlogTask): ?><div class="task-row"><span class="task-priority priority-<?= (int)$backlogTask['priority'] ?>"></span><a class="task-title" href="<?= h(app_url('task', ['id' => $backlogTask['id']])) ?>"><?= h($backlogTask['title']) ?></a><span class="points"><?= (int)$backlogTask['points'] ?> pts</span><?php if ($role === 'product_owner'): ?><form method="post" action="<?= h(app_url('project', ['id' => $projectId])) ?>" class="inline-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="project_id" value="<?= $projectId ?>"><input type="hidden" name="task_id" value="<?= (int)$backlogTask['id'] ?>"><input type="hidden" name="action" value="delete_task"><button class="icon-button" title="Delete backlog task">×</button></form><?php endif; ?></div><?php endforeach; ?></div><?php else: ?><p class="muted">The backlog is clear.</p><?php endif; ?>
            <?php if ($role === 'product_owner'): ?><form method="post" action="<?= h(app_url('project', ['id' => $projectId])) ?>" class="stack compact-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="add_task"><input type="hidden" name="project_id" value="<?= $projectId ?>"><h3>Add a backlog task</h3><label>Title<input name="title" required maxlength="200"></label><label>Description<textarea name="description" rows="2"></textarea></label><div class="form-row"><label>Priority<select name="priority"><option value="1">Low</option><option value="2" selected>Medium</option><option value="3">High</option><option value="4">Critical</option></select></label><label>Story points<select name="points"><?php foreach ([1,2,3,5,8,13,21] as $point): ?><option value="<?= $point ?>"><?= $point ?></option><?php endforeach; ?></select></label></div><button class="button button-primary" type="submit">Add to backlog</button></form><?php endif; ?>
        </section>
        <div class="stack">
            <section class="panel"><p class="eyebrow">YOUR TEAM</p><h2>Members</h2><div class="member-list"><?php foreach ($team as $member): ?><div class="member-row"><span class="avatar"><?= h(strtoupper(substr($member['name'], 0, 1))) ?></span><span class="member-name"><strong><?= h($member['name']) ?></strong><small><?= h($member['email']) ?></small></span><span class="role-tag"><?= h(str_replace('_', ' ', $member['role'])) ?></span></div><?php endforeach; ?></div><?php if ($role === 'product_owner'): ?><form method="post" action="<?= h(app_url('project', ['id' => $projectId])) ?>" class="stack compact-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="add_member"><input type="hidden" name="project_id" value="<?= $projectId ?>"><label>Member email<input type="email" name="email" required placeholder="teammate@example.com"></label><label>Project role<select name="role"><option value="scrum_master">Scrum master</option><option value="member">Team member</option><option value="product_owner">Product owner</option></select></label><button class="button button-quiet">Add member</button></form><?php endif; ?></section>
            <?php if ($role === 'scrum_master'): ?><section class="panel"><p class="eyebrow">SPRINT PLANNING</p><h2>Create a sprint</h2><form method="post" action="<?= h(app_url('project', ['id' => $projectId])) ?>" class="stack compact-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="create_sprint"><input type="hidden" name="project_id" value="<?= $projectId ?>"><label>Name<input name="name" required placeholder="Sprint 2"></label><label>Goal<input name="goal" maxlength="255"></label><div class="form-row"><label>Start<input type="date" name="start_date" required></label><label>End<input type="date" name="end_date" required></label></div><label>Capacity (points)<input type="number" name="capacity" min="1" value="21" required></label><button class="button button-primary">Create sprint</button></form></section><?php endif; ?>
            <?php if ($role === 'scrum_master' && $backlog): $plannedSprints = array_values(array_filter($sprints, static fn($s) => $s['status'] === 'planned')); ?><?php if ($plannedSprints): ?><section class="panel"><p class="eyebrow">SPRINT BACKLOG</p><h2>Plan backlog work</h2><?php foreach ($plannedSprints as $plannedSprint): ?><form method="post" action="<?= h(app_url('project', ['id' => $projectId])) ?>" class="stack compact-form plan-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="add_to_sprint"><input type="hidden" name="project_id" value="<?= $projectId ?>"><input type="hidden" name="sprint_id" value="<?= (int)$plannedSprint['id'] ?>"><label><?= h($plannedSprint['name']) ?><select name="task_id" required><?php foreach ($backlog as $item): ?><option value="<?= (int)$item['id'] ?>"><?= h($item['title']) ?> · <?= (int)$item['points'] ?> pts</option><?php endforeach; ?></select></label><button class="button button-quiet">Add task</button></form><?php endforeach; ?></section><?php endif; ?><?php endif; ?>
        </div>
    </div>
    <?php
elseif ($page === 'task' && $task):
    $projectId = (int)$task['project_id'];
    $isAssignee = (int)$task['assignee_id'] === (int)$user['id'];
    ?>
    <div class="breadcrumb"><a href="<?= h(app_url('dashboard')) ?>">Projects</a><span>/</span><a href="<?= h(app_url('project', ['id' => $projectId])) ?>"><?= h($task['project_name']) ?></a><span>/</span>Task</div>
    <div class="page-heading"><div><p class="eyebrow">TASK DETAIL · <?= h(strtoupper(str_replace('_', ' ', $role))) ?></p><h1><?= h($task['title']) ?></h1><p class="muted"><?= h($task['description'] ?: 'No description provided.') ?></p></div><span class="status status-<?= h($task['status']) ?>"><?= h(str_replace('_', ' ', $task['status'])) ?></span></div>
    <div class="two-column task-detail-grid"><section class="panel"><div class="task-facts"><div><span class="eyebrow">PRIORITY</span><strong><?= ['','Low','Medium','High','Critical'][(int)$task['priority']] ?></strong></div><div><span class="eyebrow">STORY POINTS</span><strong><?= (int)$task['points'] ?></strong></div><div><span class="eyebrow">TIME LOGGED</span><strong><?= (int)$task['spent_minutes'] ?> min</strong></div><div><span class="eyebrow">SPRINT</span><strong><?= h($task['sprint_name'] ?: 'Backlog') ?></strong></div></div>
        <?php if ($role === 'product_owner'): ?><form method="post" action="<?= h(app_url('task', ['id' => $task['id']])) ?>" class="stack compact-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="edit_task"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><label>Title<input name="title" value="<?= h($task['title']) ?>" required></label><label>Description<textarea name="description" rows="3"><?= h($task['description']) ?></textarea></label><div class="form-row"><label>Priority<select name="priority"><?php foreach ([1=>'Low',2=>'Medium',3=>'High',4=>'Critical'] as $value=>$label): ?><option value="<?= $value ?>" <?= (int)$task['priority'] === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label><label>Points<select name="points"><?php foreach ([1,2,3,5,8,13,21] as $value): ?><option value="<?= $value ?>" <?= (int)$task['points'] === $value ? 'selected' : '' ?>><?= $value ?></option><?php endforeach; ?></select></label></div><button class="button button-quiet">Save task</button></form><?php endif; ?>
        <?php if ($task['sprint_status'] === 'active' && $role === 'member' && !$task['assignee_id']): ?><form method="post" action="<?= h(app_url('task', ['id' => $task['id']])) ?>"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="take_task"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><button class="button button-primary">Take this task</button></form><?php endif; ?>
        <?php if ($task['sprint_status'] === 'active' && ($role === 'scrum_master' || $isAssignee)): ?><form method="post" action="<?= h(app_url('task', ['id' => $task['id']])) ?>" class="form-row task-controls"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="task_status"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><label>Status<select name="status"><?php foreach (['todo'=>'To do','in_progress'=>'In progress','review'=>'Review','done'=>'Done'] as $value=>$label): ?><option value="<?= h($value) ?>" <?= $task['status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label><button class="button button-primary">Update status</button></form><?php endif; ?>
        <?php if ($task['sprint_status'] === 'active' && $isAssignee): ?><form method="post" action="<?= h(app_url('task', ['id' => $task['id']])) ?>" class="form-row task-controls"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="log_time"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><label>Log minutes<input type="number" name="minutes" min="1" max="1440" required></label><button class="button button-quiet">Add time</button></form><?php endif; ?></section>
        <section class="panel"><p class="eyebrow">TEAM DISCUSSION</p><h2>Comments</h2><?php if ($comments): ?><div class="comments"><?php foreach ($comments as $comment): ?><article class="comment"><div><strong><?= h($comment['name']) ?></strong><time><?= h($comment['created_at']) ?></time></div><p><?= nl2br(h($comment['body'])) ?></p></article><?php endforeach; ?></div><?php else: ?><p class="muted">No comments yet.</p><?php endif; ?><form method="post" action="<?= h(app_url('task', ['id' => $task['id']])) ?>" class="stack compact-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="add_comment"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><label>Add a comment<textarea name="body" rows="3" required maxlength="3000"></textarea></label><button class="button button-primary">Post comment</button></form></section></div>
    <?php
else:
    http_response_code(404);
    ?><section class="empty-state"><p class="eyebrow">NOT FOUND</p><h1>We couldn’t find that page.</h1><a class="button button-primary" href="<?= h(app_url(current_user() ? 'dashboard' : 'login')) ?>">Continue</a></section><?php
endif;

page_footer();
