<?php
declare(strict_types=1);

function loadTicker(PDO $pdo): array {
    try {
        $row = $pdo->query('SELECT message, enabled FROM home_ticker WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // До первого открытия редактора таблицы ещё нет.
        if ($e->getCode() !== '42S02') throw $e;
        $row = false;
    }
    return $row ?: ['message' => '', 'enabled' => false];
}

function renderTicker(string $message): void {
    ?>
    <link rel="stylesheet" href="/css/ticker.css?v=<?= filemtime(__DIR__ . '/../css/ticker.css') ?>">
    <aside class="home-ticker">
      <?php for ($i = 0; $i < 5; $i++): ?>
        <span <?= $i ? 'aria-hidden="true"' : '' ?>><?= htmlspecialchars($message) ?></span>
      <?php endfor; ?>
    </aside>
    <?php
}
