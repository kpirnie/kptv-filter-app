<?php

/**
 * Missing Streams View
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

// setup the user id
$userId = KPTV_User::get_current_user()->id;

// Configure database via constructor
$dbconf = (array) KPTV::get_setting('database');

// fire up the datatables class
$dt = new class ($dbconf) extends KPT\DataTables {
    public function getBulkActions(): array
    {
        $actions = parent::getBulkActions();
        unset($actions['actions']['delete']);
        return $actions;
    }
};

// setup the row actions - extract from view_configs
$bulkActionsConfig = KPTV::view_configs('missing', userId: $userId)->bulk;

// setup the row actions - extract from view_configs
$rowActionsConfig = KPTV::view_configs('missing', userId: $userId)->row;

// configure the datatable
$dt->table('kptv_stream_missing m')
    ->primaryKey('m.id')  // Use qualified primary key
    ->join('LEFT', 'kptv_stream_providers p', 'm.p_id = p.id AND m.u_id = p.u_id')
    ->join('LEFT', 'kptv_streams s', 'm.stream_id = s.id AND m.u_id = s.u_id AND m.p_id = s.p_id')
    ->where([
        [ // unless specified as OR, it should always be AND
            'field' => 'm.u_id',
            'comparison' => '=', // =, !=, >, <, <>, <=, >=, LIKE, NOT LIKE, IN, NOT IN, REGEXP
            'value' => $userId
        ],
    ])
    ->tableClass('uk-table uk-table-divider uk-table-small uk-margin-bottom')
    ->columns([
        'm.id' => 'ID',
        'm.stream_id' => "StreamID",
        'COALESCE(s.s_stream_uri, "N/A") AS TheStream' => "Stream",
        'COALESCE(s.s_orig_name, "N/A") AS TheOrigName' => 'Original Name',
        'p.sp_name' => 'Provider',
    ])
    ->columnClasses([
        'm.id' => 'hide-col',
        'm.stream_id' => 'hide-col',
        'TheStream' => 'txt-truncate',
        'TheOrigName' => 'txt-truncate',
        'p.sp_name' => 'txt-truncate',
    ])
    ->sortable(['TheOrigName', 'p.sp_name'])
    ->defaultSort('TheOrigName', 'ASC')
    ->perPage(25)
    ->pageSizeOptions([25, 50, 100, 250], true)
    ->bulkActions(true, $bulkActionsConfig)
    ->actionGroups($rowActionsConfig);

// Missing records are removed through the scoped row and bulk callbacks.
$action = $_POST['action'] ?? $_GET['action'] ?? null;
if (is_string($action) && preg_replace('/[^a-zA-Z0-9_.-]/', '', trim($action)) === 'delete_record') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Use the missing stream removal action.']);
    exit;
}

// Handle AJAX requests (before any HTML output)
\KPTV::handleDataTableAjax($dt);

// pull in the header
KPTV::pull_header();
?>
<h2 class="kptv-heading uk-heading-bullet">Missing Streams</h2>
<p class="uk-text-meta uk-margin-remove-top">These streams exist in your database, but not at any of your providers.</p>
<div class="uk-border-bottom">
    <?php

    // pull in the control panel
    KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'top']);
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
    KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'bottom']);
    ?>
</div>
<?php

// pull in the footer
KPTV::pull_footer();
