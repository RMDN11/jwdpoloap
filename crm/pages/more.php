<?php
declare(strict_types=1);

$crmTitle = 'More';

$items = [
    ['title' => 'Automation Follow Up', 'description' => 'Follow up otomatis pemicu program & antrean', 'icon' => 'fa-solid fa-clock-rotate-left', 'href' => 'index.php?page=automation-followup'],
    ['title' => 'Template Pesan', 'description' => 'Kelola template pesan', 'icon' => 'fa-regular fa-file-lines', 'href' => 'index.php?page=templates'],
    ['title' => 'Auto Reply', 'description' => 'Atur balasan otomatis', 'icon' => 'fa-solid fa-robot', 'href' => 'index.php?page=auto-reply'],
    ['title' => 'Kelola Grup', 'description' => 'Daftar dan pengelolaan grup', 'icon' => 'fa-solid fa-users', 'href' => 'index.php?page=manage-groups'],
    ['title' => 'Analytics', 'description' => 'Baca data prospek & kualitas lead', 'icon' => 'fa-solid fa-chart-line', 'href' => 'index.php?page=analytics'],
    ['title' => 'Plotting', 'description' => 'Bandingkan CSV antar batch', 'icon' => 'fa-solid fa-code-compare', 'href' => 'index.php?page=plotting'],
    ['title' => 'Konfirmasi Lanjut', 'description' => 'Tandai peserta lanjut atau tidak & alasan', 'icon' => 'fa-solid fa-user-xmark', 'href' => 'index.php?page=cek-lanjut'],
    ['title' => 'Peserta Baru', 'description' => 'Peserta antrean belum ada kelas: simpan kontak & chat personal', 'icon' => 'fa-solid fa-user-plus', 'href' => 'index.php?page=peserta-baru'],
    ['title' => 'Google Contacts', 'description' => 'Auto-save nomor baru ke Google Contacts & export vCard', 'icon' => 'fa-solid fa-address-book', 'href' => 'index.php?page=google-contacts'],
];
?>
<section class="page-head">
    <span class="eyebrow">Workspace</span>
    <h1>More</h1>
    <p>Fitur pendukung CRM dikumpulkan di satu tempat.</p>
</section>

<div class="action-list">
    <?php foreach ($items as $item): ?>
        <a href="<?= htmlspecialchars($item['href']) ?>">
            <i class="<?= htmlspecialchars($item['icon']) ?>"></i>
            <div>
                <strong><?= htmlspecialchars($item['title']) ?></strong>
                <span><?= htmlspecialchars($item['description']) ?></span>
            </div>
            <i class="fa-solid fa-chevron-right"></i>
        </a>
    <?php endforeach; ?>

    <a href="logout.php">
        <i class="fa-solid fa-right-from-bracket danger"></i>
        <div>
            <strong>Keluar</strong>
            <span>Logout akun</span>
        </div>
        <i class="fa-solid fa-chevron-right"></i>
    </a>
</div>
