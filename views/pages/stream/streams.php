<?php

/**
 * Streams View
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

// make sure we've got our namespaces...
use \KPT\DataTables;

// Check the route before using it to scope the stream table.
$type_filter = $which ?? 'live';
$active_filter = $type ?? 'active';
$valid_types = ['live' => 0, 'vod' => 4, '247' => 5, 'series' => 10, 'other' => null];
$valid_active = ['active' => 1, 'inactive' => 0, 'all' => null];

if (!is_string($type_filter) || !array_key_exists($type_filter, $valid_types)
    || !is_string($active_filter) || !array_key_exists($active_filter, $valid_active)) {
    http_response_code(404);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Stream page not found.']);
    } else {
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Stream page not found.';
    }
    exit;
}

$type_value = $valid_types[$type_filter];
$active_value = $valid_active[$active_filter];
$other_type = $type_filter === 'other' ? 1 : 0;
$heading = $other_type === 0 && isset($type) ? ucfirst($active_filter) . ' ' : '';
$heading .= ($type_filter === '247' ? '24/7' : ucfirst($type_filter)) . ' Streams';

// setup the user id
$userId = \KPTV_User::get_current_user()->id;

// setup the stream forms and actions
$viewConfig = \KPTV::view_configs('streams', userId: $userId, streamActive: $active_value);
$formFieldsConfig = $viewConfig->form ?? [];
if ($other_type === 0) {
    // Typed pages pin the stream type through the table scope.
    unset($formFieldsConfig['s_type_id']);
}
$rowActionsConfig = $viewConfig->row ?? [];
$bulkActionsConfig = $viewConfig->bulk ?? [];

$providerOptions = $formFieldsConfig['p_id']['options'];
$providerNameCounts = array_count_values($providerOptions);
foreach ($providerOptions as $providerId => $name) {
    if ($providerNameCounts[$name] > 1) {
        $providerOptions[$providerId] = sprintf('%s (ID %d)', $name, $providerId);
    }
}

// Configure database via constructor
$dbconf = (array) \KPTV::get_setting('database');

// Use the scoped removal callback instead of the library's bulk table delete.
$dt = new class ($dbconf) extends DataTables {
    public function getBulkActions(): array
    {
        $actions = parent::getBulkActions();
        unset($actions['actions']['delete']);
        return $actions;
    }
};

$sourceType = $other_type === 1 ? 99 : $type_value;
$sourceActive = $other_type === 1 ? null : $active_value;
$removeStreams = static function (array $ids, \KPT\Database $db) use ($userId, $sourceType, $sourceActive): int|false {
    $result = $db->query('CALL RemoveOwnedStreams(?, ?, ?, ?)')
        ->bind([$userId, json_encode(array_values($ids), JSON_THROW_ON_ERROR), $sourceType, $sourceActive])
        ->single()
        ->fetch();

    return (int)($result->removed ?? 0) ?: false;
};

$deleteConfirm = 'Are you sure you want to delete the selected streams?';
$bulkActions = $bulkActionsConfig[$type_filter] ?? [];
$bulkActions['deletestreams'] = [
    'label' => 'Delete Selected',
    'icon' => 'trash',
    'class' => 'uk-button-danger',
    'confirm' => $deleteConfirm,
    'callback' => $removeStreams,
];

// configure the datatable
$dt->table('kptv_streams s')
    ->primaryKey('s.id')  // Use qualified primary key
    ->join('LEFT', 'kptv_stream_providers p', 's.p_id = p.id AND s.u_id = p.u_id')
    ->where(array_filter([
        [ // unless specified as OR, it should always be AND
            'field' => 's.u_id',
            'comparison' => '=', // =, !=, >, <, <>, <=, >=, LIKE, NOT LIKE, IN, NOT IN, REGEXP
            'value' => $userId
        ],
        ($other_type === 1) ? null : [
            'field' => 's_type_id',
            'comparison' => '=', // =, !=, >, <, <>, <=, >=, LIKE, NOT LIKE, IN, NOT IN, REGEXP
            'value' => $type_value
        ],
        ($sourceActive === null) ? null : [
            'field' => 's_active',
            'comparison' => '=', // =, !=, >, <, <>, <=, >=, LIKE, NOT LIKE, IN, NOT IN, REGEXP
            'value' => $active_value,
            'pinned' => false,
        ],
        [ // unless specified as OR, it should always be AND
            'field' => 's_other',
            'comparison' => '=', // =, !=, >, <, <>, <=, >=, LIKE, NOT LIKE, IN, NOT IN, REGEXP
            'value' => $other_type,
        ],
    ]))
    ->filter(array_filter([
        's_orig_name'  => ['operator' => 'LIKE', 'label' => 'Original Name', 'type' => 'text', 'placeholder' => 'Search by original name'],
        's.p_id'       => ['operator' => '=', 'label' => 'Provider', 'type' => 'select', 'options' => $providerOptions],
        's_tvg_group'    => ['operator' => '=', 'label' => 'Group', 'type' => 'select', 'options' => \KPTV::getGroupNames($userId, $type_value, $other_type)],
        's_type_id'    => ($other_type === 1) ? ['operator' => '=', 'label' => 'Type', 'type' => 'select', 'options' => array_map(fn(array $st): string => $st['label'], \KPTV::stream_types())] : null,
    ]))
    ->tableClass('uk-table uk-table-divider uk-table-small uk-margin-bottom')
    ->columns(array_filter([
        's.id' => 'ID',
        's_active' => ['label' => 'Act', 'type' => 'boolean'],
        's_type_id' => ($other_type === 1) ? [
            'label' => 'Type',
            'type' => 'select',
            'options' => array_map(
                fn(array $st): string => sprintf('<span uk-icon="%s" uk-tooltip="%s"></span>', $st['icon'], $st['label']),
                \KPTV::stream_types()
            ),
            'html' => true,
        ] : null,
        's_channel' => 'Ch',
        's_name' => 'Name',
        's_orig_name' => 'Orig. Name',
        's_tvg_group' => 'Group',
        's_tvg_id' => 'TVG ID',
        'p.sp_name' => 'Provider',
        's_tvg_logo' => ['label' => 'Logo', 'type' => 'image'],
    ]))
    ->columnClasses([
        's.id' => 'hide-col',
        's_tvg_logo' => 'uk-min-width',
        's_tvg_id' => 'txt-truncate',
        'p.sp_name' => 'txt-truncate',
    ])
    ->sortable(['s_name', 's_channel', 's_tvg_group', 's_tvg_id', 'p.sp_name'])
    ->defaultSort('s_name', 'ASC')
    ->inlineEditable(['s_active', 's_channel', 's_guide', 's_name', 's_tvg_logo', 's_tvg_group', 's_tvg_id',])
    ->perPage(25)
    ->pageSizeOptions([25, 50, 100, 250], true)
    ->bulkActions(true, $bulkActions)
    ->fileUpload(allowedExtensions: ['jpg', 'jpeg', 'png', 'gif'])
    ->addForm('Add a Stream', $formFieldsConfig, class: 'uk-grid-small uk-grid')
    ->editForm('Update a Stream', $formFieldsConfig, class: 'uk-grid-small uk-grid')
    ->actionGroups([
        [
            'playstream' => [
                'icon' => 'play',
                'title' => 'Try to Play Stream',
                'class' => 'play-stream uk-margin-tiny-full',
                'href' => '#{s_orig_name}',
                'attributes' => [
                    'data-stream-url' => '{s_stream_uri}',
                    'data-stream-name' => '{s_orig_name}',
                ]
            ],
            'copystream' => [
                'icon' => 'link',
                'title' => 'Copy Stream Link',
                'class' => 'copy-link uk-margin-tiny-full',
                'href' => '{s_stream_uri}',
            ]
        ],
        $rowActionsConfig[$type_filter] ?? [],
        ['edit'],
        [
            'deletestream' => [
                'icon' => 'trash',
                'title' => 'Delete Stream',
                'confirm' => 'Are you sure you want to delete this stream?',
                'success_message' => 'Record deleted successfully',
                'error_message' => 'Failed to delete stream',
                'callback' => static fn ($rowId, $row, $db) => $removeStreams([$rowId], $db),
            ],
        ],
    ]);

// validate submitted provider IDs against the signed-in user's provider list
foreach ($_POST as $field => $providerId) {
    if (preg_replace('/[^a-zA-Z0-9_.-]/', '', trim($field)) !== 'p_id') {
        continue;
    }

    if (!is_string($providerId) || !array_key_exists($providerId, $formFieldsConfig['p_id']['options'])) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Select one of your providers.']);
        exit;
    }
}

// Stream deletion is available through the scoped row and bulk callbacks.
$action = $_POST['action'] ?? $_GET['action'] ?? null;
if (is_string($action) && preg_replace('/[^a-zA-Z0-9_.-]/', '', trim($action)) === 'delete_record') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Use the stream removal action.']);
    exit;
}

// Handle AJAX requests (before any HTML output)
\KPTV::handleDataTableAjax($dt);

// pull in the header
\KPTV::pull_header();
?>
<h2 class="kptv-heading uk-heading-bullet"><?php echo htmlspecialchars($heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h2>
<div class="">
    <?php

    // pull in the control panel
    \KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'top']);
    ?>
</div>
<div class="uk-margin the-datatable">
    <?php

    // write out the datatable component
    echo $dt->renderDataTableComponent();
    ?>
</div>
<div class="">
    <?php

    // pull in the control panel
    \KPTV::include_view('common/control-panel', ['dt' => $dt, 'position' => 'bottom']);
    ?>
</div>
<?php

// pull in the footer
\KPTV::pull_footer();
