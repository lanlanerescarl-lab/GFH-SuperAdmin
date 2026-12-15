<?php
/**
 * System Settings (/superadmin/settings) — SA.2b role permissions editor.
 *
 * Scope selector switches between Group defaults (read-only reference) and any registered
 * organization. For Super Admin on an organization scope, Manager, Staff and Cashier each render
 * checkboxes, a Save form and a separate Reset to default form (each with CSRF). Admin is always
 * read-only with a "Locked" note. Group Viewers see read-only tables only, with no write controls.
 *
 * @var \Gfh\Core\View\SuperAdminView $this
 * @var \Gfh\Core\View\SuperAdminAssetUrls $assets
 * @var string $basePath
 * @var string $csrf
 * @var string $scope
 * @var 'defaults'|'organization' $mode
 * @var array{id: string, slug: string, name: string, short_name: string, status: string}|null $organization
 * @var list<array{id: string, slug: string, name: string, short_name: string, status: string}> $organizations
 * @var list<array<string, mixed>> $roles
 * @var string|null $scopeWarning
 * @var bool $canEdit
 * @var string|null $errorRole
 * @var array<string, string> $roleErrors
 * @var array<string, array{view: bool, edit: bool, delete: bool}> $submittedFlags
 */
$scope ??= 'defaults';
$mode ??= 'defaults';
$organization ??= null;
$organizations ??= [];
$roles ??= [];
$scopeWarning ??= null;
$canEdit ??= false;
$errorRole ??= null;
$roleErrors ??= [];
$submittedFlags ??= [];

$settingsUrl = $basePath . '/superadmin/settings';
$isOrgScope = $mode === 'organization' && is_array($organization);
$knownRoleKeys = array_map(static fn (array $r): string => (string) $r['role'], $roles);
$hasUnmatchedRoleError = $roleErrors !== [] && ($errorRole === null || !in_array($errorRole, $knownRoleKeys, true));

$this->layout('layout');
$this->start('title');
echo $this->e('System Settings');
$this->end();

if ($isOrgScope && $canEdit):
    $this->start('head');
?>
    <script type="module" src="<?= $this->e($assets->url('js/permissions-matrix.js')) ?>"></script>
<?php
    $this->end();
endif;
?>
<?= $this->partial('partials/page-header', [
    'title' => 'System Settings',
    'subtitle' => 'Organization role-permission matrix, organization controls and platform reference.',
]) ?>

<section class="sa-section" aria-labelledby="sa-perm-matrix-heading">
    <div class="sa-section__head">
        <div>
            <p class="sa-kicker">Access control</p>
            <h2 class="sa-section__title" id="sa-perm-matrix-heading">Organization role-permission matrix</h2>
        </div>
    </div>
    <p class="sa-muted sa-perm-intro">Group defaults are read-only and changed only by migration. Select an organization to view or override Manager, Staff and Cashier permissions. Edit requires View, and Delete requires Edit.</p>

    <div class="card sa-filter-card">
        <form class="sa-filter-form sa-filter-form--scope" method="get" action="<?= $this->e($settingsUrl) ?>">
            <div class="field sa-filter-field sa-filter-field--wide">
                <label class="field__label" for="sa-settings-scope">Scope</label>
                <select id="sa-settings-scope" name="scope">
                    <option value="defaults"<?= !$isOrgScope ? ' selected' : '' ?>>Group defaults (read-only reference)</option>
<?php if ($organizations !== []): ?>
                    <optgroup label="Organizations">
<?php foreach ($organizations as $orgOpt): ?>
                        <option value="<?= $this->e($orgOpt['id']) ?>"<?= $isOrgScope && $organization['id'] === $orgOpt['id'] ? ' selected' : '' ?>><?= $this->e($orgOpt['name']) ?> (<?= $this->e($orgOpt['slug']) ?>)</option>
<?php endforeach; ?>
                    </optgroup>
<?php endif; ?>
                </select>
            </div>
            <div class="sa-filter-actions">
                <button class="button sa-filter-btn" type="submit">Show permissions</button>
<?php if ($isOrgScope): ?>
                <a class="button button--ghost sa-filter-btn" href="<?= $this->e($settingsUrl) ?>">View group defaults</a>
<?php endif; ?>
            </div>
        </form>
    </div>

<?php if ($scopeWarning !== null): ?>
    <div class="sa-info-banner" role="status">
        <?= $this->partial('partials/badge', ['label' => 'Notice', 'tone' => 'warn']) ?>
        <p class="sa-info-banner__text"><?= $this->e($scopeWarning) ?></p>
    </div>
<?php endif; ?>

<?php if ($isOrgScope): ?>
    <div class="sa-info-banner" role="status">
        <?= $this->partial('partials/badge', ['label' => 'Organization scope', 'tone' => 'info']) ?>
        <p class="sa-info-banner__text">
            Showing effective permissions for <strong><?= $this->e($organization['name']) ?></strong> (<code class="sa-mono"><?= $this->e($organization['slug']) ?></code>).
<?php if ($canEdit): ?>
            Changes are saved one role at a time, audited, and take effect on the next request.
<?php else: ?>
            Read-only view of defaults and active overrides for this organization.
<?php endif; ?>
        </p>
    </div>
<?php else: ?>
    <div class="sa-info-banner" role="status">
        <?= $this->partial('partials/badge', ['label' => 'Group defaults', 'tone' => 'neutral']) ?>
        <p class="sa-info-banner__text">Read-only reference seeded by migration. Choose an organization above to review or edit per-organization overrides.</p>
    </div>
<?php endif; ?>

<?php if ($hasUnmatchedRoleError): ?>
    <div class="sa-perm-alert" role="alert">
        <p class="sa-perm-alert__title">Could not save permissions</p>
        <ul class="sa-perm-alert__list">
<?php foreach ($roleErrors as $errMsg): ?>
            <li><?= $this->e($errMsg) ?></li>
<?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

    <div class="sa-perm-grid">
<?php foreach ($roles as $roleData): ?>
<?php
    $roleKey = (string) $roleData['role'];
    $roleLabel = (string) $roleData['label'];
    $isLocked = (bool) $roleData['locked'];
    $isEditableCard = $isOrgScope && $canEdit && (bool) $roleData['editable'];
    $overrideCount = (int) $roleData['override_count'];
    $hasCardError = $errorRole === $roleKey && $roleErrors !== [];
    $cardHeadingId = 'sa-perm-role-' . $roleKey;
    $saveAction = $isOrgScope
        ? $settingsUrl . '/permissions/' . rawurlencode($organization['id']) . '/' . rawurlencode($roleKey)
        : '';
    $resetAction = $saveAction !== '' ? $saveAction . '/reset' : '';
?>
        <article class="card sa-perm-card" aria-labelledby="<?= $this->e($cardHeadingId) ?>">
            <div class="card__header sa-perm-card__head">
                <div>
                    <h3 class="card__title" id="<?= $this->e($cardHeadingId) ?>"><?= $this->e($roleLabel) ?></h3>
<?php if ($isLocked): ?>
                    <p class="card__subtitle">Locked. The Admin role always uses group defaults and cannot be edited or reset.</p>
<?php elseif (!$isOrgScope): ?>
                    <p class="card__subtitle">Group default flags for <?= $this->e($roleLabel) ?> (read-only).</p>
<?php elseif ($overrideCount > 0): ?>
                    <p class="card__subtitle"><?= $this->e((string) $overrideCount) ?> <?= $overrideCount === 1 ? 'module overridden' : 'modules overridden' ?> for <?= $this->e($organization['name']) ?>.</p>
<?php else: ?>
                    <p class="card__subtitle">Using group defaults for all seven modules.</p>
<?php endif; ?>
                </div>
                <div class="sa-perm-card__badges">
<?php if ($isLocked): ?>
                    <?= $this->partial('partials/badge', ['label' => 'Locked', 'tone' => 'neutral']) ?>
<?php elseif (!$isOrgScope): ?>
                    <?= $this->partial('partials/badge', ['label' => 'Default', 'tone' => 'neutral']) ?>
<?php elseif ($overrideCount > 0): ?>
                    <?= $this->partial('partials/badge', ['label' => 'Override', 'tone' => 'warn']) ?>
<?php else: ?>
                    <?= $this->partial('partials/badge', ['label' => 'Default', 'tone' => 'neutral']) ?>
<?php endif; ?>
                </div>
            </div>

<?php if ($hasCardError): ?>
            <div class="sa-perm-alert" role="alert">
                <p class="sa-perm-alert__title">Could not update <?= $this->e($roleLabel) ?> permissions</p>
                <ul class="sa-perm-alert__list">
<?php foreach ($roleErrors as $errMsg): ?>
                    <li><?= $this->e($errMsg) ?></li>
<?php endforeach; ?>
                </ul>
            </div>
<?php endif; ?>

<?php if ($isEditableCard): ?>
            <form class="sa-perm-form" method="post" action="<?= $this->e($saveAction) ?>" data-sa-perm-form novalidate>
                <input type="hidden" name="_csrf" value="<?= $this->e($csrf) ?>">
<?php endif; ?>
                <div class="table-wrap">
                    <table class="data-table sa-perm-table">
                        <thead>
                            <tr>
                                <th scope="col">Module</th>
                                <th scope="col" class="sa-perm-col-flag">View</th>
                                <th scope="col" class="sa-perm-col-flag">Edit</th>
                                <th scope="col" class="sa-perm-col-flag">Delete</th>
                                <th scope="col" class="sa-perm-col-source">Source</th>
                            </tr>
                        </thead>
                        <tbody>
<?php foreach ($roleData['modules'] as $mod): ?>
<?php
    $modKey = (string) $mod['module'];
    $modLabel = (string) $mod['label'];
    $modErrorKey = 'permissions.' . $modKey;
    $modError = $hasCardError ? ($roleErrors[$modErrorKey] ?? null) : null;
    $modErrorId = 'sa-perm-err-' . $roleKey . '-' . $modKey;

    $viewChecked = $hasCardError && isset($submittedFlags[$modKey])
        ? $submittedFlags[$modKey]['view']
        : (bool) $mod['view'];
    $editChecked = $hasCardError && isset($submittedFlags[$modKey])
        ? $submittedFlags[$modKey]['edit']
        : (bool) $mod['edit'];
    $deleteChecked = $hasCardError && isset($submittedFlags[$modKey])
        ? $submittedFlags[$modKey]['delete']
        : (bool) $mod['delete'];

    $sourceTone = (string) $mod['source'] === 'override' ? 'warn' : 'neutral';
    $sourceLabel = (string) $mod['source_label'];
?>
                            <tr data-sa-perm-row="<?= $this->e($modKey) ?>"<?= $modError !== null ? ' class="sa-perm-row--error"' : '' ?>>
                                <td>
                                    <span class="sa-perm-module__name"><?= $this->e($modLabel) ?></span>
                                    <span class="sa-cell-sub"><code class="sa-mono"><?= $this->e($modKey) ?></code></span>
<?php if ($modError !== null): ?>
                                    <p class="field-error sa-inline-error" id="<?= $this->e($modErrorId) ?>" role="alert"><?= $this->e($modError) ?></p>
<?php endif; ?>
                                </td>
<?php if ($isEditableCard): ?>
<?php
    $flagDefs = [
        'view' => ['label' => 'View', 'checked' => $viewChecked],
        'edit' => ['label' => 'Edit', 'checked' => $editChecked],
        'delete' => ['label' => 'Delete', 'checked' => $deleteChecked],
    ];
    foreach ($flagDefs as $actionKey => $flagDef):
        $inputId = 'sa-perm-' . $roleKey . '-' . $modKey . '-' . $actionKey;
?>
                                <td class="sa-perm-col-flag">
                                    <label class="sa-check-cell" for="<?= $this->e($inputId) ?>">
                                        <input
                                            type="checkbox"
                                            class="sa-perm-checkbox"
                                            id="<?= $this->e($inputId) ?>"
                                            name="modules[<?= $this->e($modKey) ?>][<?= $this->e($actionKey) ?>]"
                                            value="1"
                                            data-sa-perm-module="<?= $this->e($modKey) ?>"
                                            data-sa-perm-action="<?= $this->e($actionKey) ?>"
                                            <?= $flagDef['checked'] ? 'checked' : '' ?>
                                            <?= $modError !== null ? 'aria-invalid="true" aria-describedby="' . $this->e($modErrorId) . '"' : '' ?>
                                        >
                                        <span class="sr-only"><?= $this->e($modLabel) ?> — <?= $this->e($flagDef['label']) ?> for <?= $this->e($roleLabel) ?></span>
                                    </label>
                                </td>
<?php endforeach; ?>
<?php else: ?>
                                <td class="sa-perm-col-flag">
                                    <span class="sa-perm-flag <?= $viewChecked ? 'sa-perm-flag--yes' : 'sa-perm-flag--no' ?>"><?= $viewChecked ? 'Yes' : 'No' ?></span>
                                </td>
                                <td class="sa-perm-col-flag">
                                    <span class="sa-perm-flag <?= $editChecked ? 'sa-perm-flag--yes' : 'sa-perm-flag--no' ?>"><?= $editChecked ? 'Yes' : 'No' ?></span>
                                </td>
                                <td class="sa-perm-col-flag">
                                    <span class="sa-perm-flag <?= $deleteChecked ? 'sa-perm-flag--yes' : 'sa-perm-flag--no' ?>"><?= $deleteChecked ? 'Yes' : 'No' ?></span>
                                </td>
<?php endif; ?>
                                <td class="sa-perm-col-source">
                                    <?= $this->partial('partials/badge', ['label' => $sourceLabel, 'tone' => $sourceTone]) ?>
                                </td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

<?php if ($isEditableCard): ?>
                <div class="sa-perm-actions">
                    <button class="button sa-action-link" type="submit">Save <?= $this->e($roleLabel) ?> permissions</button>
                </div>
            </form>

            <div class="sa-perm-reset-bar">
                <form class="sa-inline-form" method="post" action="<?= $this->e($resetAction) ?>">
                    <input type="hidden" name="_csrf" value="<?= $this->e($csrf) ?>">
                    <button class="button button--secondary sa-action-link" type="submit" aria-label="Reset <?= $this->e($roleLabel) ?> permissions to default">Reset to default</button>
                </form>
                <p class="sa-muted sa-perm-reset-note">Removes all custom overrides for <?= $this->e($roleLabel) ?> in <?= $this->e($organization['name']) ?>.</p>
            </div>
<?php endif; ?>
        </article>
<?php endforeach; ?>
    </div>
</section>

<section class="sa-section" aria-labelledby="sa-org-controls-heading">
    <div class="card sa-notice-card">
        <p class="sa-kicker">Organization controls</p>
        <h2 class="sa-section__title" id="sa-org-controls-heading">Status, features, branding, settings and platform reference</h2>
        <p class="sa-notice-card__text">Organization lifecycle controls, feature toggles, branding, and per-organization settings are managed from each organization record and will be configurable here in a future release.</p>
    </div>
</section>
