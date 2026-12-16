<?php
declare(strict_types=1);

function renderFileList(array $items, string $currentPath, array $options, string $csrf): void
{
?>
<table class="file-table">
    <thead>
    <tr>
        <th scope="col"><label class="fm-check"><input type="checkbox" id="page-select" aria-label="<?= th('انتخاب همهٔ موارد این صفحه') ?>"></label></th>
        <?php foreach (['name'=>'نام', 'type'=>'نوع', 'size'=>'حجم', 'mtime'=>'آخرین تغییر'] as $key => $title): ?>
            <?php
            $active = $options['sort'] === $key;
            $order = $active && $options['order'] === 'asc' ? 'desc' : 'asc';
            $query = ['path'=>$currentPath, 'sort'=>$key, 'order'=>$order, 'page'=>1] + $options;
            ?>
            <th scope="col"<?= $active ? ' aria-sort="' . ($order === 'desc' ? 'ascending' : 'descending') . '"' : '' ?>>
                <a class="fm-sort" href="?<?= e(buildQuery($query)) ?>"><?= th($title) ?><?php if ($active): ?> <span aria-hidden="true"><?= $order === 'desc' ? '↑' : '↓' ?></span><?php endif; ?></a>
            </th>
        <?php endforeach; ?>
        <th scope="col"><span class="fm-visually-hidden"><?= th('عملیات') ?></span></th>
    </tr>
    </thead>
    <tbody>
    <?php if (empty($items)): ?>
        <tr>
            <td colspan="6" class="empty">
                <?= ApplicationShell::icon('folder') ?>
                <strong><?= th('موردی یافت نشد') ?></strong>
                <?php if ($options['q'] !== '' || $options['type'] !== 'all' || $options['ext'] !== '' || $options['min'] !== null || $options['max'] !== null || $options['after'] !== '' || $options['before'] !== ''): ?>
                    <a href="?<?= e(buildQuery(['path'=>$currentPath, 'page'=>1])) ?>"><?= th('fm.clearFilters') ?></a>
                <?php else: ?>
                    <button type="button" data-command="mkdir"><?= th('پوشهٔ جدید') ?></button>
                <?php endif; ?>
            </td>
        </tr>
    <?php else: ?>
        <?php foreach ($items as $item): ?>
            <?php
            $relativePath = $item['relative'];
            $parentPath = getParentRelativePath($relativePath);
            $downloadLink = $item['is_dir'] ? '' : build_file_url($parentPath, $item['name']);
            $size = $item['is_dir'] ? '' : formatBytes((int)$item['size']);
            $modified = date('Y-m-d H:i:s', (int)$item['mtime']);
            $guard = managerGuard($relativePath, $item['identity'], $csrf);
            ?>
            <tr data-path="<?= e($relativePath) ?>" data-guard="<?= e($guard) ?>" data-name="<?= e($item['name']) ?>" data-size="<?= $item['is_dir'] ? '' : (int)$item['size'] ?>" data-link="<?= e($downloadLink) ?>" data-modified="<?= e($modified) ?>" data-folder="<?= $item['is_dir'] ? '1' : '0' ?>">
                <td><label class="fm-check"><input class="item-select" type="checkbox" aria-label="<?= e(t('انتخاب ') . $item['name']) ?>"></label></td>
                <td>
                    <?php if ($item['is_dir']): ?>
                        <a href="?<?= e(buildQuery(['path' => $relativePath])) ?>" class="item-link folder">
                            <?= ApplicationShell::icon('folder') ?><bdi><?= e($item['name']) ?></bdi>
                        </a>
                    <?php else: ?>
                        <button type="button" class="item-link file item-info" title="<?= e($item['name']) ?>"><?= ApplicationShell::icon('file') ?><bdi><?= e($item['name']) ?></bdi></button>
                    <?php endif; ?>
                    <span class="fm-mobile-meta"><?= $item['is_dir'] ? th('پوشه') : '<bdi dir="ltr">' . e($size) . '</bdi>' ?></span>
                    <?php if ($parentPath !== $currentPath): ?>
                        <a class="item-parent" href="?<?= e(buildQuery(['path'=>$parentPath])) ?>"><bdi><?= e($parentPath) ?></bdi></a>
                    <?php endif; ?>
                </td>
                <td><?= $item['is_dir'] ? t('پوشه') : t('فایل') ?></td>
                <td><bdi dir="ltr"><?= $item['is_dir'] ? '—' : e($size) ?></bdi></td>
                <td><bdi dir="ltr"><?= $item['mtime'] ? e($modified) : '—' ?></bdi></td>
                <td>
                    <details class="item-menu"><summary aria-label="<?= e(t('عملیات ') . $item['name']) ?>"><?= ApplicationShell::icon('dots') ?></summary><div class="actions fm-row-menu">
                        <?php if ($item['is_dir']): ?>
                            <a href="?<?= e(buildQuery(['path'=>$relativePath])) ?>"><?= th('fm.openFolder') ?></a>
                        <?php endif; ?>
                        <button type="button" class="item-info"><?= th('مشخصات') ?></button>

                        <?php if (!$item['is_dir']): ?>
                            <a href="downloadAction.php?<?= e(buildQuery(['file' => $relativePath])) ?>"><?= th('دانلود') ?></a>
                            <a href="<?= e($downloadLink) ?>" target="_blank" rel="noopener noreferrer"><?= th('لینک عمومی') ?></a>
                            <button type="button" class="copy-download-link"><?= th('کپی لینک') ?></button>
                        <?php endif; ?>
                        <button type="button" class="copy-file-path"><?= th('کپی مسیر') ?></button>
                        <button type="button" class="rename-btn"><?= th('تغییر نام') ?></button>
                        <button type="button" class="copy-btn"><?= th('کپی') ?></button>
                        <button type="button" class="move-btn"><?= th('انتقال') ?></button>
                        <button type="button" class="fm-row-cut"><?= th('برش') ?></button>
                        <button type="button" class="fm-row-library"><?= th('کتابخانهٔ رسانه') ?></button>
                        <button type="button" class="delete-btn"><?= th('انتقال به سطل زباله') ?></button>
                    </div></details>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
</table>
<?php
}

function renderFileModal(string $currentPath, string $csrf): void
{
?>
<dialog id="modal" class="fm-rename hidden" aria-labelledby="modal-title">
    <div class="modal-content">
        <button type="button" class="modal-close" id="modal-close" aria-label="<?= th('بستن') ?>">×</button>
        <h3 id="modal-title"><?= th('عملیات') ?></h3>

        <form method="post" action="actions.php" id="modal-form">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" id="modal-action">
            <input type="hidden" name="item_path" id="modal-item-path">
            <input type="hidden" name="item_guard" id="modal-item-guard">
            <input type="hidden" name="current_path" value="<?= e($currentPath) ?>">

            <div class="form-group" id="name-group">
                <label for="new_name"><?= th('نام جدید') ?></label>
                <input type="text" maxlength="235" name="new_name" id="new_name">
            </div>
            <label id="fm-extension-warning" class="fm-warning" hidden>
                <input type="checkbox" id="fm-extension-approve"><?= th('fm.extensionApproval') ?>
            </label>

            <div class="form-group" id="target-group">
                <label for="target_path"><?= th('مسیر نسبی پوشهٔ مقصد') ?></label>
                <input type="text" maxlength="1000" name="target_path" id="target_path" placeholder="<?= th('مثلاً folder1/subfolder') ?>" dir="auto">
            </div>

            <button type="submit" class="btn"><?= th('ثبت') ?></button>
        </form>
    </div>
</dialog>
<?php
}

function renderFileView(array $listing, string $path, array $options, string $csrf): void
{
    $current = '';
    $components = $path === '' ? [] : explode('/', $path);
?>
<nav class="breadcrumbs" aria-label="<?= th('مسیر پوشه') ?>">
    <a href="?path=" <?= $path === '' ? 'aria-current="location"' : '' ?>><?= th('پوشهٔ اصلی') ?></a>
    <?php foreach ($components as $index => $component): ?>
        <?php $current = $current === '' ? $component : $current . '/' . $component; ?>
        <?php if ($index === 0 && count($components) > 3): ?><details class="fm-ancestors"><summary aria-label="<?= th('fm.ancestors') ?>">…</summary><div><?php endif; ?>
        <a href="?<?= e(buildQuery(['path'=>$current])) ?>" <?= $current === $path ? 'aria-current="location"' : '' ?>><bdi><?= e($component) ?></bdi></a>
        <?php if (count($components) > 3 && $index === count($components) - 3): ?></div></details><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($path !== ''): ?><a class="up-link" href="?<?= e(buildQuery(['path'=>getParentRelativePath($path)])) ?>"><?= th('↑ پوشهٔ والد') ?></a><?php endif; ?>
</nav>
<?php if (isset($listing['scan_offset'])): ?>
    <div class="alert caution">
        <p><?= th('fm.scanWindow') ?> <?= e(I18n::number($listing['scan_offset'] + $listing['visited'])) ?> <?= th('fm.scanExamined') ?></p>
        <?php $scanQuery = ['path'=>$path, 'page'=>1] + array_diff_key($options, ['scan'=>true]); ?>
        <?php if ($listing['scan_next'] !== null): ?><a href="?<?= e(buildQuery($scanQuery + ['scan'=>$listing['scan_next']])) ?>"><?= th('fm.scanContinue') ?></a><?php endif; ?>
        <?php if ($listing['scan_offset'] > 0): ?><a href="?<?= e(buildQuery($scanQuery)) ?>"><?= th('fm.scanRestart') ?></a><?php endif; ?>
    </div>
<?php elseif ($listing['truncated']): ?><p class="alert caution"><?= th('نتیجهٔ محدود از') ?> <?= (int)$listing['visited'] ?> <?= th('عضو بررسی‌شده. برای دامنهٔ دقیق‌تر، پوشهٔ نزدیک‌تری انتخاب کنید.') ?></p><?php endif; ?>
<div class="table-shell"><?php renderFileList($listing['items'], $path, $options, $csrf); ?></div>
<footer class="pager">
    <span><?= e(I18n::number(count($listing['items']))) ?> <?= th('مورد در این صفحه ·') ?> <?= e(I18n::number((int)$listing['total'])) ?> <?= th('نتیجهٔ') ?> <?= $listing['truncated'] ? t('بررسی‌شده') : t('یافت‌شده') ?></span>
    <nav aria-label="<?= th('صفحه‌بندی') ?>">
        <?php $query = ['path'=>$path] + array_diff_key($options, ['page'=>true]); ?>
        <?php if ($listing['page'] > 1): ?><a href="?<?= e(buildQuery($query + ['page'=>$listing['page'] - 1])) ?>"><?= th('قبلی') ?></a><?php endif; ?>
        <span><?= th('صفحهٔ') ?> <?= e(I18n::number((int)$listing['page'])) ?> <?= th('از') ?> <?= e(I18n::number((int)$listing['pages'])) ?></span>
        <?php if ($listing['page'] < $listing['pages']): ?><a href="?<?= e(buildQuery($query + ['page'=>$listing['page'] + 1])) ?>"><?= th('بعدی') ?></a><?php endif; ?>
    </nav>
</footer>
<?php
}

function renderFileFilters(string $path, array $options): void
{
    $choices = [
        'scope'=>[t('دامنه'),['folder'=>t('همین پوشه'),'tree'=>t('همراه زیرپوشه‌ها')]],
        'match'=>[t('تطابق'),['contains'=>t('بخشی از نام'),'exact'=>t('نام کامل'),'extension'=>t('پسوند')]],
        'type'=>[t('نوع'),['all'=>t('همه'),'file'=>t('فایل'),'folder'=>t('پوشه'),'video'=>t('ویدیو'),'audio'=>t('صدا'),'subtitle'=>t('زیرنویس'),'archive'=>t('فشرده'),'image'=>t('تصویر')]],
        'sort'=>[t('مرتب‌سازی'),['name'=>t('نام'),'size'=>t('حجم'),'mtime'=>t('آخرین تغییر'),'type'=>t('پسوند')]],
        'order'=>[t('ترتیب'),['asc'=>t('صعودی'),'desc'=>t('نزولی')]],
        'limit'=>[t('در هر صفحه'),['25'=>t('۲۵'),'50'=>t('۵۰'),'100'=>t('۱۰۰'),'200'=>t('۲۰۰')]],
    ];
?>
<form id="file-filters" method="get" class="filters">
    <input type="hidden" name="path" value="<?= e($path) ?>">
    <label class="search-label"><?= th('جستجو') ?><input type="search" name="q" maxlength="60" value="<?= e($options['q']) ?>" placeholder="<?= th('نام فایل یا پوشه') ?>"></label>
    <button class="btn" type="submit"><?= th('اعمال') ?></button>
    <details class="advanced-filters"><summary><?= th('مرتب‌سازی و فیلترها') ?></summary>
        <div class="filters">
    <?php foreach ($choices as $key => [$label,$values]): ?>
        <label><?= e($label) ?><select name="<?= e($key) ?>">
            <?php foreach ($values as $value => $title): ?>
                <option value="<?= e((string)$value) ?>" <?= (string)$options[$key] === (string)$value ? 'selected' : '' ?>><?= e($title) ?></option>
            <?php endforeach; ?>
        </select></label>
    <?php endforeach; ?>
        <?php foreach (['ext'=>[t('پسوند'),'text'],'min'=>[t('کمینهٔ بایت'),'number'],'max'=>[t('بیشینهٔ بایت'),'number'],
            'after'=>[t('از تاریخ'),'date'],'before'=>[t('تا تاریخ'),'date']] as $key => [$label,$type]): ?>
            <label><?= e($label) ?><input name="<?= e($key) ?>" type="<?= e($type) ?>" min="0" value="<?= e((string)$options[$key]) ?>"></label>
        <?php endforeach; ?>
        </div>
    </details>
</form>
<?php
}
