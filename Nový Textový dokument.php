<?php
/**
 * Game Repository Launcher
 * Single-file PHP app for uploading ZIP repositories and launching browser games.
 *
 * Safe scope:
 * - Accepts .zip files only.
 * - Extracts projects into ./repositories/{slug}/
 * - Serves static browser games via index.html in an iframe.
 * - Blocks dangerous server-side extensions from uploaded repositories.
 * - Does NOT execute uploaded PHP/Python/Node/etc. code.
 *
 * Requirements:
 * - PHP 8+
 * - ZipArchive extension enabled
 * - Web server must allow PHP file uploads
 */

declare(strict_types=1);

session_start();

const APP_NAME = 'Repo Arcade';
const REPOSITORY_DIR = __DIR__ . '/repositories';
const MAX_UPLOAD_BYTES = 80_000_000;

$dangerousExtensions = [
    'php', 'php3', 'php4', 'php5', 'phtml', 'phar',
    'exe', 'bat', 'cmd', 'sh', 'bash', 'zsh', 'ps1',
    'py', 'rb', 'pl', 'cgi', 'jar', 'class', 'dll', 'so',
    'node', 'mjs', 'cjs'
];

$allowedStaticExtensions = [
    'html', 'htm', 'css', 'js', 'json', 'txt', 'md',
    'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico',
    'mp3', 'wav', 'ogg', 'mp4', 'webm',
    'ttf', 'otf', 'woff', 'woff2',
    'wasm', 'map'
];

function ensureStorage(): void
{
    if (!is_dir(REPOSITORY_DIR)) {
        mkdir(REPOSITORY_DIR, 0755, true);
    }

    $htaccess = REPOSITORY_DIR . '/.htaccess';
    if (!file_exists($htaccess)) {
        file_put_contents($htaccess, "Options -Indexes\nAddType text/plain .php .phtml .phar .cgi .pl .py .rb .sh .bash .zsh .ps1\n");
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = [
        'type' => $type,
        'message' => $message,
    ];
}

function consumeFlash(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

function redirectHome(): never
{
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

function slugify(string $name): string
{
    $name = strtolower($name);
    $name = preg_replace('/[^a-z0-9\-_]+/', '-', $name) ?? 'project';
    $name = trim($name, '-_');
    return $name !== '' ? $name : 'project';
}

function uniqueSlug(string $base): string
{
    $slug = slugify($base);
    $candidate = $slug;
    $i = 2;

    while (is_dir(REPOSITORY_DIR . '/' . $candidate)) {
        $candidate = $slug . '-' . $i;
        $i++;
    }

    return $candidate;
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $items = scandir($dir);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            rrmdir($path);
        } else {
            unlink($path);
        }
    }

    rmdir($dir);
}

function safePathInside(string $base, string $target): bool
{
    $base = rtrim(str_replace('\\', '/', $base), '/') . '/';
    $target = str_replace('\\', '/', $target);
    return str_starts_with($target, $base);
}

function extensionOf(string $path): string
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
}

function validateZipEntries(ZipArchive $zip, array $dangerousExtensions): array
{
    $errors = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false) {
            $errors[] = 'ZIP obsahuje nečitelnou položku.';
            continue;
        }

        $normalized = str_replace('\\', '/', $name);

        if (str_contains($normalized, '../') || str_starts_with($normalized, '/')) {
            $errors[] = 'ZIP obsahuje nebezpečnou cestu: ' . htmlspecialchars($name);
        }

        $extension = extensionOf($normalized);
        if ($extension !== '' && in_array($extension, $dangerousExtensions, true)) {
            $errors[] = 'Blokovaný typ souboru: .' . $extension . ' (' . htmlspecialchars($name) . ')';
        }
    }

    return $errors;
}

function findLaunchFile(string $projectDir): ?string
{
    $candidates = [
        'index.html',
        'index.htm',
        'dist/index.html',
        'public/index.html',
        'build/index.html',
    ];

    foreach ($candidates as $candidate) {
        $path = $projectDir . '/' . $candidate;
        if (is_file($path)) {
            return $candidate;
        }
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($projectDir, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getFilename()) === 'index.html') {
            $full = str_replace('\\', '/', $file->getPathname());
            $base = str_replace('\\', '/', rtrim($projectDir, '/')) . '/';
            return ltrim(substr($full, strlen($base)), '/');
        }
    }

    return null;
}

function projectMetaPath(string $slug): string
{
    return REPOSITORY_DIR . '/' . $slug . '/.repo-meta.json';
}

function writeProjectMeta(string $slug, string $title, ?string $launchFile): void
{
    $meta = [
        'slug' => $slug,
        'title' => $title,
        'launchFile' => $launchFile,
        'uploadedAt' => date(DATE_ATOM),
    ];

    file_put_contents(projectMetaPath($slug), json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function readProjectMeta(string $slug): array
{
    $path = projectMetaPath($slug);
    if (!is_file($path)) {
        return [
            'slug' => $slug,
            'title' => $slug,
            'launchFile' => findLaunchFile(REPOSITORY_DIR . '/' . $slug),
            'uploadedAt' => null,
        ];
    }

    $json = file_get_contents($path);
    $data = json_decode((string)$json, true);

    if (!is_array($data)) {
        return [
            'slug' => $slug,
            'title' => $slug,
            'launchFile' => null,
            'uploadedAt' => null,
        ];
    }

    return $data;
}

function listProjects(): array
{
    ensureStorage();
    $items = scandir(REPOSITORY_DIR);
    if ($items === false) {
        return [];
    }

    $projects = [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || str_starts_with($item, '.')) {
            continue;
        }

        $path = REPOSITORY_DIR . '/' . $item;
        if (!is_dir($path)) {
            continue;
        }

        $projects[] = readProjectMeta($item);
    }

    usort($projects, function (array $a, array $b): int {
        return strcmp((string)($b['uploadedAt'] ?? ''), (string)($a['uploadedAt'] ?? ''));
    });

    return $projects;
}

function handleUpload(array $dangerousExtensions): void
{
    if (!isset($_FILES['repoZip'])) {
        flash('error', 'Nenahrál se žádný soubor.');
        redirectHome();
    }

    $file = $_FILES['repoZip'];

    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        flash('error', 'Upload selhal. Zkontroluj velikost souboru a nastavení PHP.');
        redirectHome();
    }

    if (($file['size'] ?? 0) > MAX_UPLOAD_BYTES) {
        flash('error', 'ZIP je moc velký. Limit je ' . round(MAX_UPLOAD_BYTES / 1_000_000) . ' MB.');
        redirectHome();
    }

    $originalName = (string)($file['name'] ?? 'project.zip');
    $extension = extensionOf($originalName);
    if ($extension !== 'zip') {
        flash('error', 'Povoleny jsou jen .zip soubory.');
        redirectHome();
    }

    $title = trim((string)($_POST['title'] ?? pathinfo($originalName, PATHINFO_FILENAME)));
    if ($title === '') {
        $title = pathinfo($originalName, PATHINFO_FILENAME);
    }

    $zip = new ZipArchive();
    $opened = $zip->open((string)$file['tmp_name']);
    if ($opened !== true) {
        flash('error', 'ZIP nejde otevřít.');
        redirectHome();
    }

    $validationErrors = validateZipEntries($zip, $dangerousExtensions);
    if ($validationErrors !== []) {
        $zip->close();
        flash('error', implode('<br>', array_slice($validationErrors, 0, 8)));
        redirectHome();
    }

    ensureStorage();
    $slug = uniqueSlug($title);
    $projectDir = REPOSITORY_DIR . '/' . $slug;
    mkdir($projectDir, 0755, true);

    $extractOk = $zip->extractTo($projectDir);
    $zip->close();

    if (!$extractOk) {
        rrmdir($projectDir);
        flash('error', 'ZIP se nepodařilo rozbalit.');
        redirectHome();
    }

    $realProjectDir = realpath($projectDir);
    if ($realProjectDir === false || !safePathInside(REPOSITORY_DIR, $realProjectDir)) {
        rrmdir($projectDir);
        flash('error', 'Projekt skončil mimo povolenou složku. Upload zrušen.');
        redirectHome();
    }

    $launchFile = findLaunchFile($projectDir);
    writeProjectMeta($slug, $title, $launchFile);

    if ($launchFile === null) {
        flash('warning', 'Repozitář byl nahrán, ale nenašel jsem index.html. Projekt zatím nepůjde spustit.');
    } else {
        flash('success', 'Repozitář nahrán. Launch file: ' . htmlspecialchars($launchFile));
    }

    redirectHome();
}

function handleDelete(): void
{
    $slug = slugify((string)($_POST['slug'] ?? ''));
    if ($slug === '') {
        flash('error', 'Chybí slug projektu.');
        redirectHome();
    }

    $path = REPOSITORY_DIR . '/' . $slug;
    if (!is_dir($path)) {
        flash('error', 'Projekt neexistuje.');
        redirectHome();
    }

    rrmdir($path);
    flash('success', 'Projekt smazán.');
    redirectHome();
}

function projectLaunchUrl(array $project): ?string
{
    $launch = $project['launchFile'] ?? null;
    $slug = $project['slug'] ?? null;

    if (!is_string($launch) || !is_string($slug) || $launch === '') {
        return null;
    }

    $parts = array_map('rawurlencode', explode('/', $launch));
    return 'repositories/' . rawurlencode($slug) . '/' . implode('/', $parts);
}

ensureStorage();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'upload') {
        handleUpload($dangerousExtensions);
    }

    if ($action === 'delete') {
        handleDelete();
    }

    flash('error', 'Neznámá akce.');
    redirectHome();
}

$projects = listProjects();
$selectedSlug = isset($_GET['play']) ? slugify((string)$_GET['play']) : null;
$selectedProject = null;

foreach ($projects as $project) {
    if (($project['slug'] ?? '') === $selectedSlug) {
        $selectedProject = $project;
        break;
    }
}

$flashMessages = consumeFlash();
?>
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(APP_NAME) ?></title>
    <style>
        :root {
            --bg: #070711;
            --panel: rgba(18, 18, 32, 0.82);
            --panel2: rgba(255, 255, 255, 0.055);
            --line: rgba(255, 255, 255, 0.12);
            --text: #ffffff;
            --muted: rgba(255, 255, 255, 0.66);
            --hot: #ff477e;
            --purple: #7c3aed;
            --cyan: #22d3ee;
            --green: #34d399;
            --yellow: #facc15;
            --danger: #fb7185;
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            min-height: 100%;
            background:
                radial-gradient(circle at 20% 0%, rgba(124, 58, 237, 0.34), transparent 32rem),
                radial-gradient(circle at 90% 20%, rgba(255, 71, 126, 0.22), transparent 30rem),
                var(--bg);
            color: var(--text);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        .layout {
            display: grid;
            grid-template-columns: 380px 1fr;
            min-height: 100vh;
        }

        .sidebar {
            border-right: 1px solid var(--line);
            background: rgba(0, 0, 0, 0.28);
            backdrop-filter: blur(18px);
            padding: 24px;
            overflow-y: auto;
        }

        .main {
            padding: 24px;
            display: flex;
            flex-direction: column;
            gap: 18px;
            min-width: 0;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 22px;
        }

        .logo {
            width: 44px;
            height: 44px;
            display: grid;
            place-items: center;
            border-radius: 16px;
            background: linear-gradient(135deg, var(--hot), var(--purple));
            box-shadow: 0 12px 32px rgba(124, 58, 237, 0.35);
            font-weight: 950;
        }

        h1,
        h2,
        h3,
        p {
            margin-top: 0;
        }

        h1 {
            margin-bottom: 0;
            font-size: 26px;
            letter-spacing: -0.04em;
        }

        .muted {
            color: var(--muted);
        }

        .card {
            border: 1px solid var(--line);
            background: var(--panel);
            border-radius: 24px;
            box-shadow: 0 24px 70px rgba(0, 0, 0, 0.28);
        }

        .upload-card {
            padding: 18px;
            margin-bottom: 18px;
        }

        .field {
            display: grid;
            gap: 8px;
            margin-bottom: 12px;
        }

        label {
            font-size: 13px;
            color: var(--muted);
            font-weight: 700;
        }

        input[type="text"],
        input[type="file"] {
            width: 100%;
            border: 1px solid var(--line);
            border-radius: 14px;
            background: rgba(255, 255, 255, 0.06);
            color: white;
            padding: 12px 13px;
            outline: none;
        }

        input[type="file"]::file-selector-button {
            border: 0;
            border-radius: 999px;
            padding: 8px 12px;
            margin-right: 10px;
            background: var(--purple);
            color: white;
            font-weight: 800;
            cursor: pointer;
        }

        .button,
        button {
            appearance: none;
            border: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 42px;
            border-radius: 999px;
            padding: 10px 16px;
            background: linear-gradient(135deg, var(--hot), var(--purple));
            color: white;
            font-weight: 900;
            cursor: pointer;
            box-shadow: 0 14px 32px rgba(124, 58, 237, 0.28);
        }

        .button.secondary,
        button.secondary {
            background: rgba(255, 255, 255, 0.08);
            box-shadow: none;
            border: 1px solid var(--line);
        }

        .button.danger,
        button.danger {
            background: rgba(251, 113, 133, 0.14);
            color: #fecdd3;
            border: 1px solid rgba(251, 113, 133, 0.25);
            box-shadow: none;
        }

        .flash {
            padding: 12px 14px;
            border-radius: 16px;
            margin-bottom: 10px;
            border: 1px solid var(--line);
            background: rgba(255, 255, 255, 0.06);
            line-height: 1.45;
        }

        .flash.success {
            border-color: rgba(52, 211, 153, 0.32);
            background: rgba(52, 211, 153, 0.1);
        }

        .flash.error {
            border-color: rgba(251, 113, 133, 0.32);
            background: rgba(251, 113, 133, 0.1);
        }

        .flash.warning {
            border-color: rgba(250, 204, 21, 0.32);
            background: rgba(250, 204, 21, 0.1);
        }

        .project-list {
            display: grid;
            gap: 12px;
        }

        .project-card {
            padding: 14px;
            border: 1px solid var(--line);
            border-radius: 18px;
            background: rgba(255, 255, 255, 0.055);
        }

        .project-card.active {
            border-color: rgba(34, 211, 238, 0.55);
            background: rgba(34, 211, 238, 0.08);
        }

        .project-title {
            font-weight: 950;
            margin-bottom: 6px;
            letter-spacing: -0.02em;
        }

        .project-meta {
            font-size: 12px;
            color: var(--muted);
            overflow-wrap: anywhere;
            line-height: 1.45;
        }

        .project-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-top: 12px;
        }

        .hero {
            padding: 22px;
        }

        .hero h2 {
            font-size: clamp(28px, 4vw, 58px);
            line-height: 0.94;
            letter-spacing: -0.07em;
            margin-bottom: 10px;
        }

        .player-shell {
            flex: 1;
            min-height: 520px;
            overflow: hidden;
            position: relative;
        }

        .player-topbar {
            height: 58px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 0 16px;
            border-bottom: 1px solid var(--line);
            background: rgba(255, 255, 255, 0.045);
        }

        .iframe-wrap {
            height: calc(100% - 58px);
            background: #000;
        }

        iframe {
            width: 100%;
            height: 100%;
            border: 0;
            display: block;
            background: #000;
        }

        .empty {
            min-height: 520px;
            display: grid;
            place-items: center;
            text-align: center;
            padding: 32px;
        }

        .empty-inner {
            max-width: 680px;
        }

        .pill-row {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 14px;
        }

        .pill {
            padding: 8px 11px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.07);
            border: 1px solid var(--line);
            color: var(--muted);
            font-size: 13px;
            font-weight: 700;
        }

        .docs {
            padding: 20px;
            line-height: 1.65;
        }

        code {
            padding: 2px 6px;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.08);
            color: #cffafe;
        }

        pre {
            overflow: auto;
            padding: 16px;
            border-radius: 18px;
            border: 1px solid var(--line);
            background: rgba(0, 0, 0, 0.3);
        }

        @media (max-width: 980px) {
            .layout {
                grid-template-columns: 1fr;
            }

            .sidebar {
                border-right: 0;
                border-bottom: 1px solid var(--line);
            }

            .player-shell,
            .empty {
                min-height: 70vh;
            }
        }
    </style>
</head>
<body>
    <div class="layout">
        <aside class="sidebar">
            <div class="brand">
                <div class="logo">RA</div>
                <div>
                    <h1><?= htmlspecialchars(APP_NAME) ?></h1>
                    <div class="muted">uploadni ZIP, spusť browser hru</div>
                </div>
            </div>

            <?php foreach ($flashMessages as $message): ?>
                <div class="flash <?= htmlspecialchars((string)$message['type']) ?>">
                    <?= $message['message'] ?>
                </div>
            <?php endforeach; ?>

            <form class="card upload-card" method="post" enctype="multipart/form-data">
                <input type="hidden" name="action" value="upload">

                <h3>Nahrát repozitář</h3>
                <p class="muted">Nahraj ZIP s hrou. Uvnitř by měl být <code>index.html</code>.</p>

                <div class="field">
                    <label for="title">Název projektu</label>
                    <input id="title" name="title" type="text" placeholder="Třeba Nightbound Survivors">
                </div>

                <div class="field">
                    <label for="repoZip">ZIP soubor</label>
                    <input id="repoZip" name="repoZip" type="file" accept=".zip" required>
                </div>

                <button type="submit">Uploadnout</button>
            </form>

            <h3>Repozitáře</h3>
            <div class="project-list">
                <?php if ($projects === []): ?>
                    <div class="project-card">
                        <div class="project-title">Zatím prázdno</div>
                        <div class="project-meta">Nahraj první ZIP a rozjedeš arkádu.</div>
                    </div>
                <?php endif; ?>

                <?php foreach ($projects as $project): ?>
                    <?php
                    $slug = (string)($project['slug'] ?? '');
                    $launchUrl = projectLaunchUrl($project);
                    $isActive = $selectedProject && (($selectedProject['slug'] ?? '') === $slug);
                    ?>
                    <div class="project-card <?= $isActive ? 'active' : '' ?>">
                        <div class="project-title"><?= htmlspecialchars((string)($project['title'] ?? $slug)) ?></div>
                        <div class="project-meta">
                            slug: <code><?= htmlspecialchars($slug) ?></code><br>
                            launch: <?= $launchUrl ? '<code>' . htmlspecialchars((string)$project['launchFile']) . '</code>' : '<span style="color:#fecdd3">nenalezen index.html</span>' ?><br>
                            upload: <?= htmlspecialchars((string)($project['uploadedAt'] ?? 'unknown')) ?>
                        </div>
                        <div class="project-actions">
                            <?php if ($launchUrl): ?>
                                <a class="button" href="?play=<?= rawurlencode($slug) ?>">Spustit</a>
                                <a class="button secondary" href="<?= htmlspecialchars($launchUrl) ?>" target="_blank" rel="noopener">Nové okno</a>
                            <?php endif; ?>
                            <form method="post" onsubmit="return confirm('Fakt smazat projekt?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
                                <button class="danger" type="submit">Smazat</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </aside>

        <main class="main">
            <?php if ($selectedProject && projectLaunchUrl($selectedProject)): ?>
                <section class="card player-shell">
                    <div class="player-topbar">
                        <div>
                            <strong><?= htmlspecialchars((string)($selectedProject['title'] ?? $selectedProject['slug'])) ?></strong>
                            <span class="muted"> · <?= htmlspecialchars((string)$selectedProject['launchFile']) ?></span>
                        </div>
                        <a class="button secondary" target="_blank" rel="noopener" href="<?= htmlspecialchars((string)projectLaunchUrl($selectedProject)) ?>">Fullscreen-ish</a>
                    </div>
                    <div class="iframe-wrap">
                        <iframe
                            src="<?= htmlspecialchars((string)projectLaunchUrl($selectedProject)) ?>"
                            sandbox="allow-scripts allow-pointer-lock allow-forms allow-same-origin"
                            allow="fullscreen; gamepad; autoplay"
                        ></iframe>
                    </div>
                </section>
            <?php else: ?>
                <section class="card hero">
                    <h2>Tvůj mini Steam pro vlastní HTML hry.</h2>
                    <p class="muted">
                        Tohle je bezpečný launcher: nahraješ ZIP, appka najde <code>index.html</code>
                        a pustí hru v iframe. Ideální pro Canvas/JS hry, Phaser, PixiJS, Godot HTML5 build nebo náš survivors projekt.
                    </p>
                    <div class="pill-row">
                        <div class="pill">PHP single-file</div>
                        <div class="pill">ZIP upload</div>
                        <div class="pill">static game hosting</div>
                        <div class="pill">iframe launcher</div>
                        <div class="pill">blokuje server-side kód</div>
                    </div>
                </section>

                <section class="card empty">
                    <div class="empty-inner">
                        <h2>Jak má ZIP vypadat?</h2>
                        <p class="muted">Nejjednodušší struktura:</p>
                        <pre><code>my-game.zip
└── index.html
└── assets/
    ├── player.png
    └── music.ogg</code></pre>
                        <p class="muted">
                            Nebo build složka: <code>dist/index.html</code>, <code>public/index.html</code>,
                            případně <code>build/index.html</code>.
                        </p>
                    </div>
                </section>
            <?php endif; ?>

            <section class="card docs">
                <h3>Důležité bezpečnostní omezení</h3>
                <p class="muted">
                    Nahrané repozitáře se tady berou jako statické webové hry. Appka záměrně blokuje
                    <code>.php</code>, <code>.py</code>, <code>.sh</code>, <code>.exe</code> a další server-side spustitelné soubory.
                    Kdyby server spouštěl cizí kód bez sandboxu, stačí jeden škodlivý upload a někdo ti může vymazat hosting,
                    ukrást data nebo převzít server. Nechceme clown fiesta.
                </p>
            </section>
        </main>
    </div>
</body>
</html>
