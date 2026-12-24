<?php

/**
 * Providers View - Refactored to use modular system
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

// setup the user id
$userId = KPTV_User::get_current_user()->id;

// setup the user string
$userForExport = KPTV::getExportToken($userId);

// Configure database via constructor
$dbconf = (array) KPTV::get_setting('database');

// use the provider cleanup callback in place of the generic bulk delete
$dt = new class ($dbconf) extends \KPT\DataTables {
    public function getBulkActions(): array
    {
        $actions = parent::getBulkActions();
        unset($actions['actions']['delete']);
        return $actions;
    }

    public function getTableSchema(): array
    {
        $schema = parent::getTableSchema();
        if (isset($schema['sp_cost'])) {
            // Pass the checked decimal string through the shared library without a numeric cast.
            $schema['sp_cost']['type'] = 'text';
        }
        return $schema;
    }
};

// setup the provider forms and actions
$viewConfig = KPTV::view_configs('providers', userId: $userId, userForExport: $userForExport);
$formFieldsConfig = $viewConfig->form;
$rowActionsConfig = $viewConfig->row;

// configure the datatable
$dt->table('kptv_stream_providers p')
    ->showAsGrid(4, 'p.sp_priority', 0)
    ->tableClass('uk-table uk-table-divider uk-table-small uk-margin-bottom')
    ->where([
        [ // unless specified as OR, it should always be AND
            'field' => 'p.u_id',
            'comparison' => '=', // =, !=, >, <, <>, <=, >=, LIKE, NOT LIKE, IN, NOT IN, REGEXP
            'value' => $userId
        ],
    ])
    ->primaryKey('p.id')
    ->columns([
        'p.id' => 'ID',
        'p.sp_should_filter' => ['type' => 'boolean', 'label' => 'Filter?'],
        'p.sp_priority' => [
            'label' => 'Priority',
        ],
        'p.sp_name' => 'Name',
        'p.sp_contact' => 'Contact',
        'p.sp_cnx_limit' => 'Connections',
        'p.sp_expires' => 'Expires',
    ])
    ->join('LEFT', 'kptv_streams s', 'p.id = s.p_id AND p.u_id = s.u_id')
    ->groupBy('p.id')
    ->calculatedColumnRaw('stream_count', 'Streams', 'COUNT(s.id)')
    ->columnClasses([
        'p.sp_priority' => 'uk-min-width',
        'p.sp_cnx_limit' => 'uk-min-width',
        'p.sp_should_filter' => 'uk-min-width',
        'stream_count' => 'uk-min-width',
        'p.id' => 'hide-col'
    ])
    ->sortable(['p.sp_priority', 'p.sp_name', 'p.sp_should_filter']) // only allow sorting on certain columns
    ->defaultSort('p.sp_priority', 'ASC')
    ->inlineEditable(['p.sp_priority', 'p.sp_name', 'p.sp_cnx_limit', 'p.sp_should_filter'])
    ->perPage(25)
    ->pageSizeOptions([25, 50, 100, 250], true) // true includes "ALL" option
    ->bulkActions(true, $viewConfig->bulk)
    ->addForm('Add a Provider', $formFieldsConfig, class: 'uk-grid-small uk-grid')
    ->editForm('Update a Provider', $formFieldsConfig, class: 'uk-grid-small uk-grid')
    ->actionGroups(array_merge($rowActionsConfig, [['edit']]))
    ->footerAggregate('stream_count', 'sum', 'all', 'Total Streams')
;

$action = $_POST['action'] ?? $_GET['action'] ?? null;
$action = is_string($action) ? preg_replace('/[^a-zA-Z0-9_.-]/', '', trim($action)) : null;

// Normalize provider costs without passing them through a floating-point value.
if (in_array($action, ['add_record', 'edit_record'], true)) {
    foreach ($_POST as $field => $value) {
        if (preg_replace('/[^a-zA-Z0-9_.-]/', '', trim((string)$field)) !== 'sp_cost') {
            continue;
        }

        $cost = is_string($value) ? trim($value) : null;
        if ($cost === '') {
            $cost = '0';
        }

        $parts = [];
        $matched = $cost !== null && preg_match('/\A([+-]?)([0-9]*)(?:\.([0-9]*))?\z/', $cost, $parts);
        $whole = ltrim($parts[2] ?? '', '0');
        $cents = rtrim($parts[3] ?? '', '0');
        if (!$matched || (($parts[2] ?? '') === '' && ($parts[3] ?? '') === '')
            || strlen($whole) > 39 || strlen($cents) > 2) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Enter a provider cost with no more than two decimal places.']);
            exit;
        }

        $sign = $parts[1] === '-' && ($whole !== '' || $cents !== '') ? '-' : '';
        $_POST[$field] = $sign . ($whole === '' ? '0' : $whole) . '.' . str_pad($cents, 2, '0');
    }
}

// Provider deletions must use the scoped cleanup callbacks.
if ($action === 'delete_record') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Use the provider removal action.']);
    exit;
}

// Handle AJAX requests (before any HTML output)
\KPTV::handleDataTableAjax($dt);

// pull in the header
KPTV::pull_header();
?>
<h2 class="kptv-heading uk-heading-bullet">Stream Providers</h2>
<div class="uk-border-bottom">
    <?php

    // pull in the control panel
    KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'top']);
    ?>
</div>
<div class="uk-margin the-datatable">
    <?php

    // write out the datatable component
    echo $dt->renderDataTableComponent();
    ?>
</div>
<div class="uk-border-top">
    <?php

    // pull in the control panel
    KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'bottom']);
    ?>
</div>
<?php

// pull in the footer
KPTV::pull_footer();
