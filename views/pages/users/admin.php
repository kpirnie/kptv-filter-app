<?php

/**
 * User Admin
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

// setup the user
$user = \KPTV_User::get_current_user();
$userId = $user->id;

// Configure database via constructor
$dbconf = (array) \KPTV::get_setting('database');

// fire up the datatables class
$dt = new \KPT\DataTables($dbconf);

// verify the DataTables token before processing admin account changes
$action = $_POST['action'] ?? '';
if (!is_string($action) || ($action !== '' && !preg_match('/\A[a-zA-Z0-9_.-]+\z/', $action))) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Invalid action.']);
    exit;
}

if (in_array($action, ['add_record', 'delete_record'], true)) {
    $token = $_SERVER['HTTP_X_KPT_DATATABLES_TOKEN'] ?? $_POST['_token'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token) || !hash_equals($dt->getCsrfToken(), $token)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Invalid or missing security token']);
        exit;
    }
}

if ($action === 'add_record') {
    $password = $_POST['u_pass'] ?? null;
    $username = $_POST['u_name'] ?? null;
    $email = $_POST['u_email'] ?? null;
    if (!is_string($password) || !\KPT\Validate::passwordStrength($password)
        || !is_string($username) || !\KPT\Validate::username($username)
        || !is_string($email) || !\KPT\Validate::email($email)
    ) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Enter a valid username, email address, and strong password.']);
        exit;
    }

    // append the server values after any submitted fields the handler normalizes
    unset($_POST['u_pass'], $_POST['u_hash'], $_POST['u_name'], $_POST['u_email']);
    $_POST['u_pass'] = \KPTV_User::hashPassword($password);
    $_POST['u_hash'] = bin2hex(random_bytes(32));
    $_POST['u_name'] = $username;
    $_POST['u_email'] = $email;
}

// check record IDs before DataTables can apply its fallback value
$dataTableAction = $_POST['action'] ?? $_GET['action'] ?? '';
$targetId = null;
if (in_array($dataTableAction, ['fetch_record', 'edit_record', 'inline_edit', 'delete_record'], true)) {
    $rawId = $dataTableAction === 'fetch_record' ? ($_GET['id'] ?? $_POST['id'] ?? null) : ($_POST['id'] ?? null);
    $targetId = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
}

$selfFields = ['u_role', 'u_active', 'locked_until'];
$isSelf = $targetId === (int)$userId;

if ($action === 'delete_record') {
    header('Content-Type: application/json');
    if ($targetId === false || $isSelf) {
        http_response_code($isSelf ? 403 : 400);
        echo json_encode([
            'success' => false,
            'message' => $isSelf ? 'You cannot delete your own account.' : 'Valid record ID is required.',
        ]);
        exit;
    }

    try {
        $result = $dt->getDatabase()->query('CALL DeleteManagedUser(?, ?)')
            ->bind([$targetId, $userId])
            ->single()
            ->fetch();
        $affected = (int)($result->affected ?? 0);
        echo json_encode([
            'success' => $affected === 1,
            'message' => $affected === 1 ? 'Record deleted successfully' : 'Record not found',
            'affected_rows' => $affected,
        ]);
    } catch (\Exception) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to delete account.']);
    }
    exit;
}

// setup the forms
$formFieldsConfig = \KPTV::view_configs('users')->form ?? [];

// remove the attributes for the add form's username field
$addForm = $formFieldsConfig;
unset($addForm['u_name']['attributes']);

// we need to add a couple fields to the addForm
$pos = array_search('u_name', array_keys($addForm)) + 1;
$addForm = array_slice($addForm, 0, $pos, true)
    + ['u_pass' => [
        'type' => 'password',
        'required' => true,
        'class' => 'uk-width-1-1 uk-margin-bottom',
        'label' => 'Password',
        'tab' => 'general',
    ]]
    + array_slice($addForm, $pos, null, true);

if ($action === 'add_record') {
    $addForm['u_hash'] = ['type' => 'hidden'];
}

// the edit whitelist and inline settings enforce the same fields disabled in the UI
$editForm = $formFieldsConfig;
$inlineFields = ['u_role', 'u_email'];
if ($isSelf && $action === 'edit_record') {
    $editForm = array_diff_key($editForm, array_flip($selfFields));
}
if ($isSelf && $action === 'inline_edit') {
    $inlineFields = ['u_email'];
}

foreach ($selfFields as $field) {
    if (!isset($editForm[$field])) {
        continue;
    }
    if ($isSelf) {
        $editForm[$field]['attributes'] = ['disabled' => 'true'];
    }
    $editForm[$field]['allow_on'] = [
        'field'    => 'id',
        'value'    => (int)$userId,
        'operator' => '==',
        'action'   => [
            'set_attributes' => ['disabled' => 'true'],
        ],
    ];
}

// configure the datatable
$dt->table('kptv_users')
    ->primaryKey('id')  // Use qualified primary key
    ->tableClass('uk-table uk-table-divider uk-table-small uk-margin-bottom')
    ->columns([
        'id' => 'ID',
        'u_role' => ['label' => 'Role', 'type' => 'select', 'options' => ['0' => 'User', '99' => 'Admin']],
        'u_active' => ['type' => 'boolean', 'label' => 'Active?'],
        'u_name' => 'Username',
        'u_email' => 'Email',
        'last_login' => 'Last Login',
    ])
    ->columnClasses([
        'id' => 'hide-col',
    ])
    ->sortable(['u_role', 'u_active', 'u_name', 'u_email'])
    ->inlineEditable($inlineFields)
    ->defaultSort('u_role', 'ASC')
    ->perPage(25)
    ->pageSizeOptions([25, 50, 100, 250], true)
    ->addForm('Add a User', $addForm, class: 'uk-grid-small uk-grid')
    ->editForm('Edit a User', $editForm, class: 'uk-grid-small uk-grid');

// Handle AJAX requests (before any HTML output)
\KPTV::handleDataTableAjax($dt);

// pull in the header
\KPTV::pull_header();
?>
<h2 class="kptv-heading uk-heading-bullet">User Admin</h2>
<div class="uk-border-bottom">
    <?php

    // pull in the control panel
    \KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'top']);
    ?>
</div>
<div class="uk-margin">
    <?php

    // write out the datatable component
    echo $dt->renderDataTableComponent();
    ?>
</div>
<div class="uk-border-top">
    <?php

    // pull in the control panel
    \KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'bottom']);
    ?>
</div>
<?php

// pull in the footer
\KPTV::pull_footer();
