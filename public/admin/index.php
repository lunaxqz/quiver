<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/helpers/layout.php';

$admin = require_role('admin');

/** Where to go back to after an action: same filters, same page. Only known keys are kept. */
function admin_url(array $src, string $anchor = ''): string
{
    $keep = [];
    foreach (['q', 'role', 'status', 'page', 'edit'] as $k) {
        if (isset($src[$k]) && is_string($src[$k]) && $src[$k] !== '' && !($k === 'page' && $src[$k] === '1')) {
            $keep[$k] = $src[$k];
        }
    }
    return '/admin/index.php' . ($keep ? '?' . http_build_query($keep) : '') . $anchor;
}

$roleLabels = [
    'teacher' => 'Teacher',
    'student' => 'Student',
    'admin'   => 'Administrator',
];

$createErrors = [];
$create = ['full_name' => '', 'username' => '', 'role' => 'teacher'];
$editErrors = [];
$editForm = null;
$resetError = '';
$resetValue = isset($_GET['reset']) && is_string($_GET['reset']) ? trim($_GET['reset']) : '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = post_str('action');

    if ($action === 'create_account' || $action === 'create_teacher') {
        $create['full_name'] = post_str('full_name');
        $create['username']  = post_str('username');
        $create['role']      = $action === 'create_teacher' ? 'teacher' : post_str('account_role');
        if ($create['role'] === '') {
            $create['role'] = 'teacher';
        }
        $temp = post_raw('temp_password');

        if (!in_array($create['role'], AccountService::ROLES, true)) {
            $createErrors['account_role'] = 'Choose a valid account role.';
        }
        if ($create['full_name'] === '' || mb_strlen($create['full_name']) > 120) {
            $createErrors['full_name'] = 'Enter the full name (up to 120 characters).';
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $create['username'])) {
            $createErrors['username'] = 'Use 3 to 30 letters, numbers, dots, dashes or underscores.';
        }
        if ($temp !== '' && (trim($temp) === '' || mb_strlen($temp) < 10 || mb_strlen($temp) > 128)) {
            $createErrors['temp_password'] = 'Use 10 to 128 non-blank characters, or leave it blank to generate one.';
        }

        if (!$createErrors) {
            try {
                $password = AccountService::createAccount($create['full_name'], $create['username'], $create['role'], $temp);
                $roleTitle = $roleLabels[$create['role']] ?? 'User';
                $_SESSION['issued'] = [
                    'heading'  => $roleTitle . ' account created for ' . $create['full_name'],
                    'username' => $create['username'],
                    'password' => $password,
                ];
                redirect('/admin/index.php');
            } catch (DuplicateUsernameException $e) {
                $createErrors['username'] = 'That username is taken. Try another one.';
            }
        }
    }

    if ($action === 'update_account') {
        $targetId   = (int) post_str('user_id');
        $fullName   = post_str('edit_full_name');
        $username   = post_str('edit_username');
        $targetRole = post_str('edit_role');
        $targetStat = post_str('edit_status');
        $back       = [];
        parse_str(post_str('back'), $back);

        if ($fullName === '' || mb_strlen($fullName) > 120) {
            $editErrors['edit_full_name'] = 'Enter a full name (up to 120 characters).';
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $username)) {
            $editErrors['edit_username'] = 'Use 3 to 30 letters, numbers, dots, dashes or underscores.';
        }
        if (!in_array($targetRole, AccountService::ROLES, true)) {
            $editErrors['edit_role'] = 'Choose a valid role.';
        }
        if (!in_array($targetStat, ['active', 'disabled'], true)) {
            $editErrors['edit_status'] = 'Choose a valid status.';
        }

        if (!$editErrors) {
            $err = AccountService::updateAccount(
                $targetId,
                $fullName,
                $username,
                $targetRole,
                $targetStat,
                (int) $admin['id']
            );
            if ($err === null) {
                unset($back['edit']);
                flash_set('Account updated.');
                redirect(admin_url($back, '#users'));
            }
            $editErrors['general'] = $err;
        }

        $editForm = [
            'id'        => $targetId,
            'full_name' => $fullName,
            'username'  => $username,
            'role'      => $targetRole,
            'status'    => $targetStat,
        ];
    }

    if ($action === 'delete_account') {
        $targetId = (int) post_str('user_id');
        $back = [];
        parse_str(post_str('back'), $back);
        unset($back['edit']);

        $err = AccountService::deleteAccount($targetId, (int) $admin['id']);
        flash_set($err ?? 'Account permanently deleted.', $err === null ? 'notice' : 'error');
        redirect(admin_url($back, '#users'));
    }

    if ($action === 'reset_password') {
        $resetValue = post_str('reset_username');
        if ($resetValue === '') {
            $resetError = 'Enter the username of the account.';
        } else {
            $result = AccountService::issueTemporaryPassword($resetValue, (int) $admin['id']);
            if ($result['ok']) {
                $_SESSION['issued'] = [
                    'heading'  => 'Temporary password issued for ' . $result['name'],
                    'username' => $resetValue,
                    'password' => $result['password'],
                ];
                redirect('/admin/index.php');
            }
            $resetError = $result['error'];
        }
    }

    if ($action === 'set_status') {
        $error = AccountService::setStatus((int) post_str('user_id'), post_str('status'), (int) $admin['id']);
        $word = post_str('status') === 'active' ? 'reactivated' : 'deactivated';
        flash_set($error ?? ('Account ' . $word . '.'), $error === null ? 'notice' : 'error');
        $back = [];
        parse_str(post_str('back'), $back);
        redirect(admin_url($back, '#users'));
    }
}

$q      = isset($_GET['q'])      && is_string($_GET['q'])      ? trim($_GET['q'])      : '';
$role   = isset($_GET['role'])   && is_string($_GET['role'])   ? $_GET['role']          : '';
$status = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status']        : '';
$page   = isset($_GET['page'])   && is_string($_GET['page'])   ? (int) $_GET['page']    : 1;
$editId = isset($_GET['edit'])   && is_string($_GET['edit'])   ? (int) $_GET['edit']    : 0;

if ($editForm === null && $editId > 0) {
    $foundEdit = AccountService::findById($editId);
    if ($foundEdit !== null) {
        $editForm = [
            'id'        => (int) $foundEdit['id'],
            'full_name' => (string) $foundEdit['full_name'],
            'username'  => (string) $foundEdit['username'],
            'role'      => (string) $foundEdit['role'],
            'status'    => (string) $foundEdit['status'],
        ];
    }
}

$people  = AccountService::search($q, $role, $status, $page);

$issued = $_SESSION['issued'] ?? null;
unset($_SESSION['issued']);   // shown this once, then gone

$backFields = ['q' => $q, 'role' => $role, 'status' => $status, 'page' => (string) $people['page']];
$back = http_build_query(array_filter($backFields, fn($v) => $v !== '' && $v !== '1'));

$focusReset = ($resetValue !== '' || $resetError !== '') && empty($createErrors) && $editForm === null;
$hasPeopleFilters = $q !== '' || $role !== '' || $status !== '';

teacher_start(
    'User accounts',
    'accounts',
    'admin',
    [],
    'Create, edit, deactivate, or issue temporary passwords for school accounts.',
    '<a class="btn" href="/admin/classes.php">Class directory &rarr;</a>'
);
?>

<?php if ($issued !== null): ?>
  <section class="issued-card" role="status" aria-label="Temporary password issued">
    <div class="issued-head">
      <div>
        <strong class="issued-title"><?= e($issued['heading']) ?></strong>
        <span class="table__sub">Account: <code>@<?= e($issued['username']) ?></code></span>
      </div>
      <?= status_mark('complete', 'Shown once') ?>
    </div>
    <div class="issued-secret-row">
      <code class="secret"><?= e($issued['password']) ?></code>
      <button class="btn btn--sm" type="button" data-copy-text="<?= e($issued['password']) ?>">Copy password</button>
    </div>
    <p class="issued-foot">Share this password directly through an approved school channel. The user must choose a new password at next sign-in.</p>
  </section>
<?php endif; ?>

<div class="admin-grid">
  <div>
    <!-- 1. User Accounts Directory -->
    <section class="panel" id="users" aria-labelledby="users-title">
      <div class="panel__head-row">
        <h2 id="users-title">User accounts</h2>
        <span class="muted-sm"><?= (int) $people['total'] ?> account<?= (int) $people['total'] === 1 ? '' : 's' ?> · Asia/Manila</span>
      </div>

      <form class="filters filters--labeled" method="get" action="/admin/index.php#users" role="search">
        <div class="filters__field filters__field--grow">
          <label class="filters__label" for="q">Search accounts</label>
          <input class="input" id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Name or username" maxlength="60">
        </div>
        <div class="filters__field">
          <label class="filters__label" for="role">Role</label>
          <select class="select" id="role" name="role" data-autosubmit>
            <option value="">All roles</option>
            <?php foreach (['teacher' => 'Teachers', 'student' => 'Students', 'admin' => 'Administrators'] as $v => $l): ?>
              <option value="<?= $v ?>"<?= $role === $v ? ' selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="filters__field">
          <label class="filters__label" for="status">Status</label>
          <select class="select" id="status" name="status" data-autosubmit>
            <option value="">Any status</option>
            <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Active</option>
            <option value="disabled"<?= $status === 'disabled' ? ' selected' : '' ?>>Inactive</option>
          </select>
        </div>
        <button class="btn" type="submit">Filter</button>
        <?php if ($hasPeopleFilters): ?>
          <a class="btn btn--quiet" href="<?= e(admin_url([], '#users')) ?>">Reset</a>
        <?php endif; ?>
      </form>

      <?php if (!$people['rows']): ?>
        <?= state_empty('No matching accounts', 'Adjust the search query, role, or status filter.', 'Clear filters', admin_url([], '#users')) ?>
      <?php else: ?>
        <div class="table-wrap">
          <table class="dir-table">
            <thead>
              <tr>
                <th scope="col">Account</th>
                <th scope="col">Role</th>
                <th scope="col">Status</th>
                <th scope="col">Last sign-in</th>
                <th scope="col" class="col-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($people['rows'] as $row):
                  $rowId = (int) $row['id'];
                  $isMe = $rowId === (int) $admin['id'];
                  $isActive = $row['status'] === 'active';
                  $needsPwChange = $isActive && (int) $row['must_change_password'] === 1;
                  $isEditingRow = $editForm !== null && (int) $editForm['id'] === $rowId;
                  $isSelected = $isEditingRow || ($resetValue !== '' && strcasecmp($resetValue, (string) $row['username']) === 0);
                  $roleWord = match ((string) $row['role']) {
                      'admin'   => 'Administrator',
                      'teacher' => 'Teacher',
                      default   => 'Student',
                  };
                  $baseKeep = ['q' => $q, 'role' => $role, 'status' => $status, 'page' => (string) $people['page']];
                  $editHref = admin_url(array_merge($baseKeep, ['edit' => (string) $rowId]), '#edit-account');
                  $resetHref = admin_url($baseKeep, '');
                  $resetHref .= (str_contains($resetHref, '?') ? '&' : '?') . 'reset=' . rawurlencode((string) $row['username']) . '#reset';
                  $confirmMsg = $isActive
                      ? 'Deactivate ' . (string) $row['full_name'] . '\'s account? Sign-in will be blocked immediately while keeping all class records.'
                      : '';
                  $deleteConfirm = 'Permanently delete ' . (string) $row['full_name'] . ' (@' . (string) $row['username'] . ')? Only accounts without class, quiz, or grading history can be permanently deleted.';
              ?>
                <tr data-account-user="<?= e((string) $row['username']) ?>"<?= $isSelected ? ' class="is-selected"' : '' ?>>
                  <td>
                    <span class="cell-primary">
                      <?= e($row['full_name']) ?>
                      <?php if ($isMe): ?><span class="role-chip">You</span><?php endif; ?>
                    </span>
                    <span class="cell-mono">@<?= e($row['username']) ?></span>
                  </td>
                  <td><?= e($roleWord) ?></td>
                  <td>
                    <?php if (!$isActive): ?>
                      <?= status_mark('neutral', 'Inactive') ?>
                    <?php elseif ($needsPwChange): ?>
                      <?= status_mark('attention', 'Temp password') ?>
                    <?php else: ?>
                      <?= status_mark('complete', 'Active') ?>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($row['last_login_at']): ?>
                      <span class="muted-sm"><?= e(friendly_manila((string) $row['last_login_at'])) ?></span>
                    <?php else: ?>
                      <span class="muted-sm">Never</span>
                    <?php endif; ?>
                  </td>
                  <td class="col-right">
                    <div class="row-actions-inline">
                      <a class="row-action-link" href="<?= e($editHref) ?>">Edit</a>
                      <?php if (!$isMe): ?>
                        <a class="row-action-link row-action-link--muted" href="<?= e($resetHref) ?>" data-reset-user="<?= e((string) $row['username']) ?>">Reset pw</a>
                        <form class="inline-form" method="post" action="/admin/index.php"<?= $confirmMsg !== '' ? ' data-confirm="' . e($confirmMsg) . '"' : '' ?>>
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="set_status">
                          <input type="hidden" name="user_id" value="<?= $rowId ?>">
                          <input type="hidden" name="status" value="<?= $isActive ? 'disabled' : 'active' ?>">
                          <input type="hidden" name="back" value="<?= e($back) ?>">
                          <button class="row-action-link row-action-link--muted" type="submit">
                            <?= $isActive ? 'Deactivate' : 'Reactivate' ?>
                          </button>
                        </form>
                        <form class="inline-form" method="post" action="/admin/index.php" data-confirm="<?= e($deleteConfirm) ?>">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="delete_account">
                          <input type="hidden" name="user_id" value="<?= $rowId ?>">
                          <input type="hidden" name="back" value="<?= e($back) ?>">
                          <button class="row-action-link row-action-link--muted row-action-link--danger" type="submit">Delete</button>
                        </form>
                      <?php else: ?>
                        <a class="row-action-link row-action-link--muted" href="/change_password.php">Password</a>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php
          $from = ($people['page'] - 1) * AccountService::PAGE_SIZE + 1;
          $to   = min($people['total'], $people['page'] * AccountService::PAGE_SIZE);
          $link = fn(int $p) => admin_url(['q' => $q, 'role' => $role, 'status' => $status, 'page' => (string) $p], '#users');
        ?>
        <nav class="pager" aria-label="Account pages">
          <span>Showing <?= $from ?>–<?= $to ?> of <?= $people['total'] ?> accounts</span>
          <span class="pager__links">
            <?php if ($people['page'] > 1): ?><a class="btn btn--sm" href="<?= e($link($people['page'] - 1)) ?>">&larr; Previous</a><?php endif; ?>
            <?php if ($people['page'] < $people['pages']): ?><a class="btn btn--sm" href="<?= e($link($people['page'] + 1)) ?>">Next &rarr;</a><?php endif; ?>
          </span>
        </nav>
      <?php endif; ?>
    </section>

    <p class="admin-footnote">Deactivating an account blocks sign-in immediately while keeping all class, quiz, and grading records intact. Permanent deletion is reserved for accounts with no academic or audit history. Manage school classes from the <a href="/admin/classes.php">Class directory</a>.</p>
  </div>

  <!-- Right Column: Operational CRUD Cards -->
  <aside class="admin-side">
    <?php if ($editForm !== null):
        $editingSelf = (int) $editForm['id'] === (int) $admin['id'];
        $cancelHref  = admin_url(['q' => $q, 'role' => $role, 'status' => $status, 'page' => (string) $people['page']], '#users');
    ?>
      <section class="panel panel--focus" id="edit-account" aria-labelledby="edit-account-title">
        <span class="panel__eyebrow panel__eyebrow--active">Editing account · #<?= (int) $editForm['id'] ?></span>
        <h2 id="edit-account-title" class="panel__title-tight">Edit account</h2>
        <p class="panel__sublead">Update profile details, role permissions, or sign-in status.</p>
        <?= error_summary($editErrors) ?>
        <form method="post" action="/admin/index.php#edit-account">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_account">
          <input type="hidden" name="user_id" value="<?= (int) $editForm['id'] ?>">
          <input type="hidden" name="back" value="<?= e($back) ?>">
          <?= field('edit_full_name', 'Full name', 'text', [
              'value' => $editForm['full_name'],
              'error' => $editErrors['edit_full_name'] ?? '',
              'required' => true,
              'maxlength' => 120,
              'autocomplete' => 'off',
          ]) ?>
          <?= field('edit_username', 'Username', 'text', [
              'value' => $editForm['username'],
              'error' => $editErrors['edit_username'] ?? '',
              'required' => true,
              'maxlength' => 30,
              'nocaps' => true,
              'autocomplete' => 'off',
          ]) ?>
          <div class="field">
            <label class="field__label" for="edit_role">Role</label>
            <select class="input" id="edit_role" name="edit_role">
              <?php foreach ($roleLabels as $rVal => $rLabel): ?>
                <option value="<?= e($rVal) ?>"<?= $editForm['role'] === $rVal ? ' selected' : '' ?><?= ($editingSelf && $rVal !== 'admin') ? ' disabled' : '' ?>><?= e($rLabel) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if (isset($editErrors['edit_role'])): ?><p class="field__error"><?= e($editErrors['edit_role']) ?></p><?php endif; ?>
          </div>
          <div class="field">
            <label class="field__label" for="edit_status">Status</label>
            <select class="input" id="edit_status" name="edit_status">
              <option value="active"<?= $editForm['status'] === 'active' ? ' selected' : '' ?>>Active</option>
              <option value="disabled"<?= $editForm['status'] === 'disabled' ? ' selected' : '' ?><?= $editingSelf ? ' disabled' : '' ?>>Inactive</option>
            </select>
            <?php if (isset($editErrors['edit_status'])): ?><p class="field__error"><?= e($editErrors['edit_status']) ?></p><?php endif; ?>
          </div>
          <div class="btn-row">
            <button class="btn btn--primary" type="submit">Save changes</button>
            <a class="btn btn--quiet" href="<?= e($cancelHref) ?>">Cancel</a>
          </div>
        </form>
      </section>
    <?php endif; ?>

    <section class="panel" id="create" aria-labelledby="create-title">
      <h2 id="create-title" class="panel__title-tight">Create account</h2>
      <p class="panel__sublead">Provision a teacher, student, or administrator account. Share the temporary password through an approved channel.</p>
      <?= error_summary($createErrors) ?>
      <form method="post" action="/admin/index.php#create">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_account">
        <div class="field">
          <label class="field__label" for="account_role">Role</label>
          <select class="input" id="account_role" name="account_role">
            <?php foreach ($roleLabels as $rVal => $rLabel): ?>
              <option value="<?= e($rVal) ?>"<?= $create['role'] === $rVal ? ' selected' : '' ?>><?= e($rLabel) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (isset($createErrors['account_role'])): ?><p class="field__error"><?= e($createErrors['account_role']) ?></p><?php endif; ?>
        </div>
        <?= field('full_name', 'Full name', 'text', [
            'value' => $create['full_name'],
            'error' => $createErrors['full_name'] ?? '',
            'placeholder' => 'e.g. Ms. Elena Dela Cruz',
            'required' => true,
            'maxlength' => 120,
            'autocomplete' => 'off',
        ]) ?>
        <?= field('username', 'Username', 'text', [
            'value' => $create['username'],
            'error' => $createErrors['username'] ?? '',
            'placeholder' => 'e.g. elena.delacruz',
            'hint' => '3–30 letters, numbers, dots, dashes, or underscores.',
            'required' => true,
            'maxlength' => 30,
            'nocaps' => true,
            'autocomplete' => 'off',
        ]) ?>
        <?= field('temp_password', 'Temporary password (optional)', 'text', [
            'error' => $createErrors['temp_password'] ?? '',
            'placeholder' => 'Leave blank to auto-generate',
            'hint' => 'Password change is required at first sign-in.',
            'maxlength' => 128,
            'autocomplete' => 'off',
        ]) ?>
        <button class="btn btn--primary btn--block" type="submit">Create account</button>
      </form>
    </section>

    <section class="panel<?= $focusReset ? ' panel--focus' : '' ?>" id="reset" aria-labelledby="reset-title">
      <span class="panel__eyebrow<?= $resetValue !== '' ? ' panel__eyebrow--active' : '' ?>" id="reset-eyebrow">
        <?= $resetValue !== '' ? 'Selected account · @' . e($resetValue) : 'Account recovery' ?>
      </span>
      <h2 id="reset-title" class="panel__title-tight">Reset temporary password</h2>
      <p class="panel__sublead">Verify the account holder's identity first. Issues a one-time password, clears login lockouts, and forces a change at next sign-in.</p>
      <?php if ($resetError !== ''): ?><div class="alert alert--error" role="alert"><?= e($resetError) ?></div><?php endif; ?>
      <form method="post" action="/admin/index.php#reset">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset_password">
        <?= field('reset_username', 'Username', 'text', [
            'value' => $resetValue,
            'placeholder' => 'e.g. maya.santos',
            'required' => true,
            'maxlength' => 40,
            'nocaps' => true,
            'autocomplete' => 'off',
        ]) ?>
        <button class="btn<?= $focusReset ? ' btn--primary' : '' ?> btn--block" id="reset-submit-btn" type="submit">Issue temporary password</button>
      </form>
    </section>
  </aside>
</div>
<?php teacher_end();
