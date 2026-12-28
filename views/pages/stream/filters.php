<?php

/**
 * Filters View - Refactored to use modular system
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

// setup the user id
$userId = \KPTV_User::get_current_user()->id;

// Configure database via constructor
$dbconf = (array) KPTV::get_setting('database');

// fire up the datatables class
$dt = new class ($dbconf) extends \KPT\DataTables {
    public function getBulkActions(): array
    {
        $actions = parent::getBulkActions();
        unset($actions['actions']['delete']);
        return $actions;
    }
};

$removeFilters = static function (array $ids, \KPT\Database $db) use ($userId): int|false {
    $result = $db->query('CALL RemoveOwnedStreamFilters(?, ?)')
        ->bind([$userId, json_encode(array_values($ids), JSON_THROW_ON_ERROR)])
        ->single()
        ->fetch();

    return (int)($result->affected ?? 0) ?: false;
};

// setup the form fields
$formFields = \KPTV::view_configs('filters', userId: $userId)->form;

// configure the datatable
$dt->table('kptv_stream_filters')
    ->theme('uikit', true)
    ->tableClass('uk-table uk-table-divider uk-table-small uk-margin-bottom')
    ->where([
        [ // unless specified as OR, it should always be AND
            'field' => 'u_id',
            'comparison' => '=', // =, !=, >, <, <>, <=, >=, LIKE, NOT LIKE, IN, NOT IN, REGEXP
            'value' => $userId
        ],
    ])
    ->columns([
        'id' => 'ID',
        'sf_active' => ['type' => 'boolean', 'label' => 'Active'],
        'sf_type_id' => [
            'label' => 'Type',
            'type' => 'select',
            'options' => [
                '0' => 'Include Name (regex)',
                '1' => 'Exclude Name',
                '2' => 'Exclude Name (regex)',
                '3' => 'Exclude Stream (regex)',
                '4' => 'Exclude Group (regex)',
            ]
        ],
        'sf_filter' => 'Filter',
    ])
    ->columnClasses([
        'id' => 'hide-col',
    ])
    ->sortable(['sf_active', 'sf_type_id',])
    ->defaultSort('sf_type_id', 'ASC')
    ->inlineEditable(['sf_active', 'sf_type_id', 'sf_filter'])
    ->perPage(25)
    ->pageSizeOptions([25, 50, 100, 250], true)
    ->bulkActions(true, [
        'deletefilters' => [
            'label' => 'Delete Selected',
            'icon' => 'trash',
            'class' => 'uk-button-danger',
            'confirm' => 'Are you sure you want to delete the selected filters?',
            'callback' => $removeFilters,
            'success_message' => 'Selected filters deleted successfully',
            'error_message' => 'Failed to delete selected filters',
        ],
    ])
    ->actionGroups([
        ['edit'],
        [
            'deletefilter' => [
                'icon' => 'trash',
                'title' => 'Delete Filter',
                'confirm' => 'Are you sure you want to delete this filter?',
                'callback' => static fn ($rowId, $row, $db) => $removeFilters([$rowId], $db),
                'success_message' => 'Filter deleted successfully',
                'error_message' => 'Failed to delete filter',
            ],
        ],
    ])
    ->addForm('Add a Filter', $formFields, class: 'uk-grid-small uk-grid')
    ->editForm('Update a Filter', $formFields, class: 'uk-grid-small uk-grid');

// Route filter writes through their scoped routines.
$action = $_POST['action'] ?? $_GET['action'] ?? null;
$action = is_string($action) ? preg_replace('/[^a-zA-Z0-9_.-]/', '', trim($action)) : null;
if ($action === 'delete_record') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Use the filter removal action.']);
    exit;
}

if (in_array($action, ['add_record', 'edit_record', 'inline_edit'], true)) {
    header('Content-Type: application/json');
    $token = $_SERVER['HTTP_X_KPT_DATATABLES_TOKEN'] ?? $_POST['_token'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token) || !hash_equals($dt->getCsrfToken(), $token)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid or missing security token']);
        exit;
    }

    $fields = [];
    foreach (['sf_type_id', 'sf_filter', 'sf_active'] as $field) {
        if (array_key_exists($field, $_POST)) {
            $fields[$field] = $_POST[$field];
        }
    }
    if ($action === 'inline_edit') {
        $field = is_string($_POST['field'] ?? null) ? trim($_POST['field']) : '';
        $fields = in_array($field, ['sf_type_id', 'sf_filter', 'sf_active'], true)
            ? [$field => $_POST['value'] ?? null]
            : [];
    }
    $id = $action === 'add_record' ? null : filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($id === false || !$fields) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid filter edit.']);
        exit;
    }

    $db = $dt->getDatabase();
    $transaction = false;
    try {
        if ($id !== null) {
            $transaction = $db->transaction();
            if (!$transaction) {
                throw new \RuntimeException('Could not start filter update');
            }
            $previous = $db->query('CALL GetOwnedFilterForUpdate(?, ?)')
                ->bind([$userId, $id])
                ->single()
                ->fetch();
            if (!$previous) {
                throw new \InvalidArgumentException('Filter not found.');
            }
            $fields += (array)$previous;
        }

        $type = filter_var($fields['sf_type_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4]]);
        $active = filter_var($fields['sf_active'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1]]);
        $pattern = $fields['sf_filter'] ?? null;
        if ($type === false || $active === false || !is_string($pattern) || mb_strlen($pattern, 'UTF-8') > 1024) {
            throw new \InvalidArgumentException('Enter a valid filter type, status, and pattern.');
        }

        $pattern = trim($pattern);
        if ($active === 1 && $pattern === '') {
            throw new \InvalidArgumentException('An active filter needs a pattern.');
        }
        if ($active === 1 && $type !== 1) {
            $validation = \Kptv\IptvSync\FilterManager::validatePattern($pattern);
            if (!$validation['valid']) {
                throw new \InvalidArgumentException('Invalid regular expression. ' . $validation['error']);
            }
        }

        $result = $db->query('CALL SaveOwnedStreamFilter(?, ?, ?, ?, ?)')
            ->bind([$userId, $id, $type, $pattern, $active])
            ->single()
            ->fetch();
        if (!$result || ($transaction && !$db->commit())) {
            throw new \RuntimeException('Could not save filter');
        }

        echo json_encode([
            'success' => true,
            'message' => $id === null ? 'Record added successfully' : 'Record updated successfully',
            'id' => $result->id,
        ]);
    } catch (\Throwable $error) {
        if ($transaction) {
            $db->rollback();
        }
        http_response_code($error instanceof \InvalidArgumentException ? 400 : 500);
        echo json_encode([
            'success' => false,
            'message' => $error instanceof \InvalidArgumentException ? $error->getMessage() : 'Could not save filter.',
        ]);
    }
    exit;
}

// Handle AJAX requests (before any HTML output)
\KPTV::handleDataTableAjax($dt);

// pull in the header
\KPTV::pull_header();
?>
<h2 class="kptv-heading uk-heading-bullet">Stream Filters</h2>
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
