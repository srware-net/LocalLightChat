<?php
declare(strict_types=1);

// ---------- managed code workspaces ----------
function llc_workspace_safe_id(string $id): string {
  $id = trim($id);
  if (!preg_match('/^ws_[a-f0-9]{16}$/', $id)) throw new RuntimeException('Invalid workspace id');
  return $id;
}

function llc_workspace_base_dir(string $workspaceId): string {
  return llc_workspaces_dir() . '/' . llc_workspace_safe_id($workspaceId);
}

function llc_workspace_project_dir(string $workspaceId): string {
  return llc_workspace_base_dir($workspaceId) . '/project';
}

function llc_workspace_snapshots_dir(string $workspaceId): string {
  return llc_workspace_base_dir($workspaceId) . '/snapshots';
}

function llc_workspace_row(PDO $db, array $u, string $workspaceId): array {
  $workspaceId = llc_workspace_safe_id($workspaceId);
  $st = $db->prepare('SELECT id,name,created_at,updated_at FROM workspaces WHERE id=? AND user_id=? LIMIT 1');
  $st->execute([$workspaceId, (string)$u['id']]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row) throw new RuntimeException('Workspace not found');
  return $row;
}

function llc_workspace_clean_name(string $name): string {
  $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? $name);
  $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
  if ($name === '') $name = 'Untitled workspace';
  if (function_exists('mb_strlen') && function_exists('mb_substr')) {
    if (mb_strlen($name, 'UTF-8') > 120) $name = mb_substr($name, 0, 120, 'UTF-8');
  } elseif (strlen($name) > 120) {
    $name = substr($name, 0, 120);
  }
  return $name;
}

function llc_workspace_normalize_rel(string $path, bool $allowEmpty = false): string {
  if (str_contains($path, "\0")) throw new RuntimeException('Invalid path');
  $path = trim(str_replace('\\', '/', $path));
  $path = preg_replace('~/+~', '/', $path) ?? $path;
  if ($path === '' || $path === '.') {
    if ($allowEmpty) return '';
    throw new RuntimeException('Missing path');
  }
  if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path)) throw new RuntimeException('Absolute paths are not allowed');
  $parts = [];
  foreach (explode('/', $path) as $part) {
    if ($part === '' || $part === '.') continue;
    if ($part === '..') throw new RuntimeException('Parent path segments are not allowed');
    if (preg_match('/[<>:"|?*\x00-\x1F]/u', $part)) throw new RuntimeException('Path contains characters that are not portable across Windows, macOS and Linux');
    if (str_ends_with($part, '.') || str_ends_with($part, ' ')) throw new RuntimeException('Path segments may not end with a dot or space');
    $baseUpper = strtoupper((string)preg_replace('/\..*$/', '', $part));
    if (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/', $baseUpper)) throw new RuntimeException('Path uses a reserved Windows filename');
    if (strlen($part) > 255) throw new RuntimeException('Path segment is too long');
    $parts[] = $part;
  }
  $rel = implode('/', $parts);
  if ($rel === '' && !$allowEmpty) throw new RuntimeException('Missing path');
  if (strlen($rel) > 1200) throw new RuntimeException('Path is too long');
  return $rel;
}

function llc_workspace_path(string $workspaceId, string $rel, bool $allowEmpty = false): string {
  $rel = llc_workspace_normalize_rel($rel, $allowEmpty);
  $root = llc_workspace_project_dir($workspaceId);
  return $rel === '' ? $root : ($root . '/' . $rel);
}

function llc_workspace_assert_no_symlink_path(string $workspaceId, string $rel, bool $includeLeaf = true): void {
  $rel = llc_workspace_normalize_rel($rel, true);
  if ($rel === '') return;
  $cur = llc_workspace_project_dir($workspaceId);
  $parts = explode('/', $rel);
  $last = count($parts) - 1;
  foreach ($parts as $i => $part) {
    if (!$includeLeaf && $i === $last) break;
    $cur .= '/' . $part;
    if (is_link($cur)) throw new RuntimeException('Symbolic links are not allowed in workspaces');
  }
}

function llc_workspace_mkdir_parent(string $workspaceId, string $rel): void {
  llc_workspace_assert_no_symlink_path($workspaceId, $rel, false);
  $dir = dirname(llc_workspace_path($workspaceId, $rel));
  if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Could not create parent directory');
  llc_workspace_assert_no_symlink_path($workspaceId, dirname($rel), true);
}

function llc_workspace_remove_tree(string $path): void {
  if ($path === '' || !file_exists($path)) return;
  if (is_link($path) || is_file($path)) { @unlink($path); return; }
  $items = @scandir($path);
  if (is_array($items)) {
    foreach ($items as $item) {
      if ($item === '.' || $item === '..') continue;
      llc_workspace_remove_tree($path . '/' . $item);
    }
  }
  @rmdir($path);
}

function llc_workspace_touch(PDO $db, string $workspaceId): void {
  $st = $db->prepare('UPDATE workspaces SET updated_at=? WHERE id=?');
  $st->execute([llc_now(), $workspaceId]);
}

function llc_workspace_file_count(string $root, int $limit = 10000): int {
  if (!is_dir($root)) return 0;
  $count = 0;
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $f) {
    if ($f->isLink() || !$f->isFile()) continue;
    $count++;
    if ($count >= $limit) break;
  }
  return $count;
}

function llc_workspace_list_items(PDO $db, array $u): array {
  $st = $db->prepare('SELECT id,name,created_at,updated_at FROM workspaces WHERE user_id=? ORDER BY updated_at DESC, created_at DESC');
  $st->execute([(string)$u['id']]);
  $items = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $id = (string)$row['id'];
    $items[] = [
      'id'=>$id,
      'name'=>(string)$row['name'],
      'created_at'=>(int)$row['created_at'],
      'updated_at'=>(int)$row['updated_at'],
      'file_count'=>llc_workspace_file_count(llc_workspace_project_dir($id), 10000),
    ];
  }
  return $items;
}

function llc_workspace_list(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  llc_json(['ok'=>true, 'workspaces'=>llc_workspace_list_items($db, $u)]);
}

function llc_workspace_create_record(PDO $db, array $u, string $requestedName): array {
  $name = llc_workspace_clean_name($requestedName !== '' ? $requestedName : 'Untitled workspace');
  $id = llc_id('ws_');
  $base = llc_workspace_base_dir($id);
  $project = $base . '/project';
  $snapshots = $base . '/snapshots';
  if (!mkdir($project, 0775, true) && !is_dir($project)) throw new RuntimeException('Could not create workspace directory');
  if (!mkdir($snapshots, 0775, true) && !is_dir($snapshots)) {
    llc_workspace_remove_tree($base);
    throw new RuntimeException('Could not create workspace snapshot directory');
  }
  $now = llc_now();
  try {
    $st = $db->prepare('INSERT INTO workspaces(id,user_id,name,created_at,updated_at) VALUES(?,?,?,?,?)');
    $st->execute([$id, (string)$u['id'], $name, $now, $now]);
  } catch (Throwable $e) {
    llc_workspace_remove_tree($base);
    throw $e;
  }
  return ['id'=>$id,'name'=>$name,'created_at'=>$now,'updated_at'=>$now,'file_count'=>0];
}

function llc_workspace_create(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $j = llc_read_json();
  $workspace = llc_workspace_create_record($db, $u, (string)($j['name'] ?? 'Untitled workspace'));
  llc_json(['ok'=>true, 'workspace'=>$workspace]);
}

function llc_workspace_import(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  if (!class_exists('ZipArchive')) llc_json(['error'=>'ZIP support is unavailable in this PHP installation (ZipArchive missing)'], 501);
  if (!isset($_FILES['file']) || !is_array($_FILES['file'])) llc_json(['error'=>'Missing ZIP file'], 400);
  $f = $_FILES['file'];
  if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) llc_json(['error'=>'ZIP upload failed'], 400);
  $tmp = (string)($f['tmp_name'] ?? '');
  $orig = (string)($f['name'] ?? 'workspace.zip');
  $size = (int)($f['size'] ?? 0);
  if ($size <= 0 || !is_file($tmp)) llc_json(['error'=>'Invalid ZIP upload'], 400);
  if ($size > llc_upload_hard_limit_bytes($db)) llc_json(['error'=>'ZIP file too large'], 413);
  if (strtolower(pathinfo($orig, PATHINFO_EXTENSION)) !== 'zip') llc_json(['error'=>'Only ZIP archives can be imported'], 400);

  $name = llc_workspace_clean_name((string)($_POST['name'] ?? pathinfo($orig, PATHINFO_FILENAME)));
  $id = llc_id('ws_');
  $base = llc_workspace_base_dir($id);
  $project = $base . '/project';
  $snapshots = $base . '/snapshots';
  if (!mkdir($project, 0775, true) && !is_dir($project)) llc_json(['error'=>'Could not create workspace directory'], 500);
  if (!mkdir($snapshots, 0775, true) && !is_dir($snapshots)) {
    llc_workspace_remove_tree($base);
    llc_json(['error'=>'Could not create workspace snapshot directory'], 500);
  }

  $zip = new ZipArchive();
  $open = $zip->open($tmp);
  if ($open !== true) {
    llc_workspace_remove_tree($base);
    llc_json(['error'=>'Could not open ZIP archive'], 400);
  }

  $maxFiles = 5000;
  $maxBytes = 200 * 1024 * 1024;
  $entries = [];
  $totalBytes = 0;
  try {
    if ($zip->numFiles > $maxFiles) throw new RuntimeException('ZIP contains too many entries (5000 max)');
    for ($i=0; $i<$zip->numFiles; $i++) {
      $stat = $zip->statIndex($i);
      if (!is_array($stat)) continue;
      $rawName = (string)($stat['name'] ?? '');
      if ($rawName === '') continue;
      $isDir = str_ends_with(str_replace('\\','/',$rawName), '/');
      $rel = llc_workspace_normalize_rel($rawName, true);
      if ($rel === '') continue;
      $entrySize = max(0, (int)($stat['size'] ?? 0));
      $totalBytes += $entrySize;
      if ($totalBytes > $maxBytes) throw new RuntimeException('ZIP expands beyond the 200 MB workspace limit');
      $entries[] = ['index'=>$i,'name'=>$rawName,'path'=>$rel,'dir'=>$isDir,'size'=>$entrySize];
    }

    // Strip one common top-level directory, as produced by most project ZIP exports.
    $top = null;
    $canStrip = !empty($entries);
    $hasNestedEntry = false;
    foreach ($entries as $e) {
      $parts = explode('/', (string)$e['path']);
      if (count($parts) >= 2) $hasNestedEntry = true;
      if ($top === null) $top = $parts[0];
      elseif ($top !== $parts[0]) { $canStrip = false; break; }
    }
    $canStrip = $canStrip && $hasNestedEntry;
    if ($canStrip && is_string($top) && $top !== '') {
      foreach ($entries as &$e) $e['path'] = substr((string)$e['path'], strlen($top) + 1);
      unset($e);
    }

    $written = 0;
    $actualBytes = 0;
    foreach ($entries as $e) {
      $rel = llc_workspace_normalize_rel((string)$e['path'], true);
      if ($rel === '') continue;
      $dest = llc_workspace_path($id, $rel);
      if (!empty($e['dir'])) {
        if (!is_dir($dest) && !mkdir($dest, 0775, true) && !is_dir($dest)) throw new RuntimeException('Could not create directory: ' . $rel);
        continue;
      }
      llc_workspace_mkdir_parent($id, $rel);
      $in = $zip->getStream((string)$e['name']);
      if (!is_resource($in)) throw new RuntimeException('Could not read ZIP entry: ' . $rel);
      $out = @fopen($dest, 'wb');
      if (!is_resource($out)) { fclose($in); throw new RuntimeException('Could not create file: ' . $rel); }
      $copied = stream_copy_to_stream($in, $out, ($maxBytes - $actualBytes) + 1);
      fclose($in); fclose($out);
      if ($copied === false) throw new RuntimeException('Could not extract file: ' . $rel);
      $actualBytes += (int)$copied;
      if ($actualBytes > $maxBytes) throw new RuntimeException('ZIP expands beyond the 200 MB workspace limit');
      $written++;
    }
    $zip->close();

    $now = llc_now();
    $st = $db->prepare('INSERT INTO workspaces(id,user_id,name,created_at,updated_at) VALUES(?,?,?,?,?)');
    $st->execute([$id, (string)$u['id'], $name, $now, $now]);
    llc_json(['ok'=>true, 'workspace'=>['id'=>$id,'name'=>$name,'created_at'=>$now,'updated_at'=>$now,'file_count'=>$written]]);
  } catch (Throwable $e) {
    try { @$zip->close(); } catch (Throwable $_) { /* already closed */ }
    llc_workspace_remove_tree($base);
    llc_json(['error'=>$e->getMessage()], 400);
  }
}

function llc_workspace_rename(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $j = llc_read_json();
  $id = (string)($j['id'] ?? '');
  llc_workspace_row($db, $u, $id);
  $name = llc_workspace_clean_name((string)($j['name'] ?? ''));
  $now = llc_now();
  $st = $db->prepare('UPDATE workspaces SET name=?, updated_at=? WHERE id=? AND user_id=?');
  $st->execute([$name, $now, $id, (string)$u['id']]);
  llc_json(['ok'=>true, 'workspace'=>['id'=>$id,'name'=>$name,'updated_at'=>$now,'file_count'=>llc_workspace_file_count(llc_workspace_project_dir($id), 10000)]]);
}

function llc_workspace_files(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $id = (string)($_GET['id'] ?? '');
  $row = llc_workspace_row($db, $u, $id);
  $root = llc_workspace_project_dir($id);
  $items = [];
  $maxEntries = 5000;
  if (is_dir($root)) {
    $it = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST
    );
    $rootNorm = rtrim(str_replace('\\','/',$root), '/');
    foreach ($it as $f) {
      if ($f->isLink()) continue;
      $abs = str_replace('\\','/',$f->getPathname());
      $rel = str_starts_with($abs, $rootNorm . '/') ? substr($abs, strlen($rootNorm) + 1) : $f->getFilename();
      $rel = llc_workspace_normalize_rel($rel, true);
      if ($rel === '') continue;
      if ($f->isDir()) {
        $items[] = ['path'=>$rel,'type'=>'directory'];
      } elseif ($f->isFile()) {
        $items[] = [
          'path'=>$rel,
          'type'=>'file',
          'size'=>(int)($f->getSize() ?: 0),
          'modified_at'=>(int)($f->getMTime() ?: 0),
        ];
      }
      if (count($items) >= $maxEntries) break;
    }
  }
  usort($items, static function(array $a, array $b): int {
    if (($a['type'] ?? '') !== ($b['type'] ?? '')) return ($a['type'] ?? '') === 'directory' ? -1 : 1;
    return strnatcasecmp((string)($a['path'] ?? ''), (string)($b['path'] ?? ''));
  });
  llc_json([
    'ok'=>true,
    'workspace'=>['id'=>(string)$row['id'],'name'=>(string)$row['name']],
    'items'=>$items,
    'truncated'=>count($items) >= $maxEntries,
  ]);
}

function llc_workspace_file_create(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $j = llc_read_json();
  $id = (string)($j['id'] ?? '');
  $row = llc_workspace_row($db, $u, $id);
  $rel = llc_workspace_normalize_rel((string)($j['path'] ?? ''));
  llc_workspace_assert_no_symlink_path($id, $rel, true);
  $file = llc_workspace_path($id, $rel);
  if (file_exists($file)) throw new RuntimeException('A file or directory already exists at that path');
  $ctx = ['id'=>$id,'name'=>(string)$row['name'],'access'=>'write','root'=>llc_workspace_project_dir($id)];
  $meta = llc_workspace_write_file($ctx, $rel, (string)($j['content'] ?? ''));
  llc_workspace_touch($db, $id);
  llc_json(['ok'=>true,'path'=>$rel,'created'=>true] + $meta);
}

function llc_workspace_uploaded_files(string $field): array {
  if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) return [];
  $src = $_FILES[$field];
  $names = $src['name'] ?? [];
  if (!is_array($names)) {
    return [[
      'name'=>(string)($src['name'] ?? ''),
      'tmp_name'=>(string)($src['tmp_name'] ?? ''),
      'error'=>(int)($src['error'] ?? UPLOAD_ERR_NO_FILE),
      'size'=>(int)($src['size'] ?? 0),
    ]];
  }
  $out = [];
  foreach ($names as $i=>$name) {
    $out[] = [
      'name'=>(string)$name,
      'tmp_name'=>(string)($src['tmp_name'][$i] ?? ''),
      'error'=>(int)($src['error'][$i] ?? UPLOAD_ERR_NO_FILE),
      'size'=>(int)($src['size'][$i] ?? 0),
    ];
  }
  return $out;
}

function llc_workspace_zip_entry_is_symlink(ZipArchive $zip, int $index): bool {
  if (!method_exists($zip, 'getExternalAttributesIndex')) return false;
  $opsys = 0;
  $attr = 0;
  if (!$zip->getExternalAttributesIndex($index, $opsys, $attr)) return false;
  // Unix file type bits live in the upper 16 bits. 0120000 denotes a symlink.
  return (((int)$attr >> 16) & 0170000) === 0120000;
}

function llc_workspace_zip_entries(ZipArchive $zip): array {
  $entries = [];
  for ($i=0; $i<$zip->numFiles; $i++) {
    $stat = $zip->statIndex($i);
    if (!is_array($stat)) continue;
    $rawName = (string)($stat['name'] ?? '');
    if ($rawName === '') continue;
    if (llc_workspace_zip_entry_is_symlink($zip, $i)) throw new RuntimeException('ZIP archives containing symbolic links are not allowed');
    $normalizedRaw = str_replace('\\','/',$rawName);
    $isDir = str_ends_with($normalizedRaw, '/');
    $rel = llc_workspace_normalize_rel($normalizedRaw, true);
    if ($rel === '') continue;
    $entries[] = [
      'index'=>$i,
      'name'=>$rawName,
      'path'=>$rel,
      'dir'=>$isDir,
      'size'=>max(0, (int)($stat['size'] ?? 0)),
    ];
  }

  // Most project archives contain one wrapper directory. Strip it just as the
  // initial workspace ZIP importer does, so adding project.zip does not create
  // project/project-files unless the archive actually has multiple roots.
  $top = null;
  $canStrip = !empty($entries);
  $hasNestedEntry = false;
  foreach ($entries as $e) {
    $parts = explode('/', (string)$e['path']);
    if (count($parts) >= 2) $hasNestedEntry = true;
    if ($top === null) $top = $parts[0];
    elseif ($top !== $parts[0]) { $canStrip = false; break; }
  }
  $canStrip = $canStrip && $hasNestedEntry;
  if ($canStrip && is_string($top) && $top !== '') {
    foreach ($entries as &$e) $e['path'] = substr((string)$e['path'], strlen($top) + 1);
    unset($e);
  }
  return $entries;
}

function llc_workspace_file_upload(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $id = (string)($_POST['id'] ?? '');
  $row = llc_workspace_row($db, $u, $id);
  $targetDir = llc_workspace_normalize_rel((string)($_POST['target_dir'] ?? ''), true);
  $replace = !empty($_POST['replace']);
  $files = llc_workspace_uploaded_files('files');
  if (!$files) llc_json(['error'=>'No files selected'], 400);
  if (count($files) > 200) llc_json(['error'=>'Too many files selected (200 max)'], 400);

  $hardLimit = llc_upload_hard_limit_bytes($db);
  $maxEntries = 5000;
  $maxExpandedBytes = 200 * 1024 * 1024;
  $uploadedBytes = 0;
  $plannedBytes = 0;
  $archives = [];
  $plan = [];
  $plannedPaths = [];
  $plannedDirs = [];
  $archiveCount = 0;

  $joinTarget = static function(string $base, string $rel): string {
    return ltrim(($base !== '' ? $base . '/' : '') . $rel, '/');
  };
  $claimFile = static function(string $rel) use (&$plannedPaths, &$plannedDirs): void {
    $key = strtolower($rel);
    if (isset($plannedPaths[$key]) || isset($plannedDirs[$key])) throw new RuntimeException('Two selected items have the same destination: ' . $rel);
    foreach ($plannedDirs as $dirKey=>$dirPath) {
      if (str_starts_with($dirKey, $key . '/')) throw new RuntimeException('A file conflicts with a directory destination: ' . $dirPath);
    }
    $plannedPaths[$key] = $rel;
    $parts = explode('/', $rel);
    array_pop($parts);
    $cur = '';
    foreach ($parts as $part) {
      $cur = $cur === '' ? $part : ($cur . '/' . $part);
      $dirKey = strtolower($cur);
      if (isset($plannedPaths[$dirKey])) throw new RuntimeException('A file conflicts with a directory destination: ' . $cur);
      $plannedDirs[$dirKey] = $cur;
    }
  };
  $claimDir = static function(string $rel) use (&$plannedPaths, &$plannedDirs): void {
    if ($rel === '') return;
    $parts = explode('/', $rel);
    $cur = '';
    foreach ($parts as $part) {
      $cur = $cur === '' ? $part : ($cur . '/' . $part);
      $key = strtolower($cur);
      if (isset($plannedPaths[$key])) throw new RuntimeException('A directory conflicts with a file destination: ' . $cur);
      $plannedDirs[$key] = $cur;
    }
  };

  try {
    foreach ($files as $fileIndex=>$f) {
      if ((int)$f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('One of the uploads failed');
      $tmp = (string)$f['tmp_name'];
      $name = (string)$f['name'];
      $size = (int)$f['size'];
      if ($size < 0 || $size > $hardLimit || !is_uploaded_file($tmp)) throw new RuntimeException('Invalid or oversized uploaded file');
      $uploadedBytes += $size;
      if ($uploadedBytes > $maxExpandedBytes) throw new RuntimeException('Uploads exceed the 200 MB workspace limit');

      $isZip = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'zip';
      if (!$isZip) {
        $baseName = llc_workspace_normalize_rel(basename(str_replace('\\','/',$name)));
        $rel = $joinTarget($targetDir, $baseName);
        $claimFile($rel);
        $plannedBytes += $size;
        if ($plannedBytes > $maxExpandedBytes) throw new RuntimeException('Uploads exceed the 200 MB workspace limit');
        $plan[] = ['kind'=>'upload','tmp'=>$tmp,'path'=>$rel,'size'=>$size];
        continue;
      }

      if (!class_exists('ZipArchive')) throw new RuntimeException('ZIP support is unavailable in this PHP installation (ZipArchive missing)');
      $zip = new ZipArchive();
      $opened = $zip->open($tmp);
      if ($opened !== true) throw new RuntimeException('Could not open ZIP archive: ' . $name);
      $archiveIndex = count($archives);
      $archives[] = $zip;
      $archiveCount++;
      $entries = llc_workspace_zip_entries($zip);
      foreach ($entries as $entry) {
        $entryPath = llc_workspace_normalize_rel((string)$entry['path'], true);
        if ($entryPath === '') continue;
        $rel = $joinTarget($targetDir, $entryPath);
        if (!empty($entry['dir'])) {
          $claimDir($rel);
          $plan[] = ['kind'=>'dir','path'=>$rel];
          continue;
        }
        $claimFile($rel);
        $entrySize = max(0, (int)($entry['size'] ?? 0));
        $plannedBytes += $entrySize;
        if ($plannedBytes > $maxExpandedBytes) throw new RuntimeException('ZIP contents expand beyond the 200 MB workspace limit');
        $plan[] = [
          'kind'=>'zip',
          'archive'=>$archiveIndex,
          'entry_name'=>(string)$entry['name'],
          'path'=>$rel,
          'size'=>$entrySize,
        ];
      }
      if (count($plan) > $maxEntries) throw new RuntimeException('Selected archives contain too many entries (5000 max)');
    }

    // Validate all destinations before changing the workspace.
    foreach ($plannedDirs as $dirPath) {
      llc_workspace_assert_no_symlink_path($id, $dirPath, true);
      $dest = llc_workspace_path($id, $dirPath);
      if (file_exists($dest) && !is_dir($dest)) throw new RuntimeException('Directory destination is occupied by a file: ' . $dirPath);
    }
    foreach ($plan as $item) {
      if (($item['kind'] ?? '') === 'dir') continue;
      $rel = (string)$item['path'];
      llc_workspace_assert_no_symlink_path($id, $rel, true);
      $dest = llc_workspace_path($id, $rel);
      if (file_exists($dest) && !is_file($dest)) throw new RuntimeException('Upload destination is not a regular file: ' . $rel);
      if (is_file($dest) && !$replace) throw new RuntimeException('File already exists: ' . $rel);
    }

    $written = [];
    $actualBytes = 0;
    $ctx = ['id'=>$id,'name'=>(string)$row['name'],'access'=>'write','root'=>llc_workspace_project_dir($id)];
    foreach ($plan as $item) {
      $kind = (string)($item['kind'] ?? '');
      $rel = (string)($item['path'] ?? '');
      if ($rel === '') continue;
      if ($kind === 'dir') {
        llc_workspace_assert_no_symlink_path($id, $rel, true);
        $destDir = llc_workspace_path($id, $rel);
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) throw new RuntimeException('Could not create directory: ' . $rel);
        continue;
      }

      llc_workspace_mkdir_parent($id, $rel);
      $dest = llc_workspace_path($id, $rel);
      $snapshotId = is_file($dest) ? llc_workspace_snapshot_file($ctx, $rel) : null;
      $tempDest = $dest . '.llc_upload_' . bin2hex(random_bytes(4));
      $out = @fopen($tempDest, 'wb');
      if (!is_resource($out)) throw new RuntimeException('Could not write uploaded file: ' . $rel);
      $in = null;
      try {
        if ($kind === 'upload') {
          $in = @fopen((string)$item['tmp'], 'rb');
        } elseif ($kind === 'zip') {
          $zip = $archives[(int)$item['archive']] ?? null;
          if (!$zip instanceof ZipArchive) throw new RuntimeException('ZIP archive is no longer available');
          $in = $zip->getStream((string)$item['entry_name']);
        }
        if (!is_resource($in)) throw new RuntimeException('Could not read uploaded content: ' . $rel);
        $copied = stream_copy_to_stream($in, $out, ($maxExpandedBytes - $actualBytes) + 1);
        if ($copied === false) throw new RuntimeException('Could not copy uploaded content: ' . $rel);
        $actualBytes += (int)$copied;
        if ($actualBytes > $maxExpandedBytes) throw new RuntimeException('Uploaded content exceeds the 200 MB workspace limit');
      } finally {
        if (is_resource($in)) fclose($in);
        fclose($out);
      }
      if (!@rename($tempDest, $dest)) {
        if (is_file($dest) && !@unlink($dest)) { @unlink($tempDest); throw new RuntimeException('Could not replace uploaded file: ' . $rel); }
        if (!@rename($tempDest, $dest)) { @unlink($tempDest); throw new RuntimeException('Could not finalize uploaded file: ' . $rel); }
      }
      $written[] = ['path'=>$rel,'size'=>(int)(@filesize($dest) ?: 0),'snapshot_id'=>$snapshotId];
    }

    foreach ($archives as $zip) { try { $zip->close(); } catch (Throwable $_) {} }
    llc_workspace_touch($db, $id);
    llc_json(['ok'=>true,'files'=>$written,'count'=>count($written),'archives'=>$archiveCount]);
  } catch (Throwable $e) {
    foreach ($archives as $zip) { try { $zip->close(); } catch (Throwable $_) {} }
    llc_json(['error'=>$e->getMessage()], 400);
  }
}


/** Resolve one chat attachment by stable attachment id, stored file id, or exact filename. */
function llc_workspace_resolve_chat_attachment(array $chatMessages, string $ref): array {
  $ref = trim($ref);
  if ($ref === '') throw new RuntimeException('workspace_import_attachment: attachment is required');

  $attachments = [];
  foreach ($chatMessages as $messageIndex=>$message) {
    if (!is_array($message)) continue;
    $role = (string)($message['role'] ?? '');
    if (!in_array($role, ['user','assistant'], true)) continue;
    $atts = $message['attachments'] ?? [];
    if (!is_array($atts)) continue;
    foreach ($atts as $attachmentIndex=>$attachment) {
      if (!is_array($attachment)) continue;
      $copy = $attachment;
      $copy['_message_index'] = (int)$messageIndex;
      $copy['_attachment_index'] = (int)$attachmentIndex;
      $attachments[] = $copy;
    }
  }

  if (!$attachments) throw new RuntimeException('No chat attachments are available to import');

  $strong = [];
  foreach ($attachments as $attachment) {
    $id = trim((string)($attachment['id'] ?? ''));
    $fileId = trim((string)($attachment['file_id'] ?? ''));
    if (($id !== '' && hash_equals($id, $ref)) || ($fileId !== '' && hash_equals($fileId, $ref))) $strong[] = $attachment;
  }
  if (count($strong) === 1) return $strong[0];
  if (count($strong) > 1) throw new RuntimeException('Attachment reference is ambiguous: ' . $ref);

  $exact = [];
  foreach ($attachments as $attachment) {
    if ((string)($attachment['name'] ?? '') === $ref) $exact[] = $attachment;
  }
  if (count($exact) === 1) return $exact[0];
  if (count($exact) > 1) {
    $ids = array_values(array_filter(array_map(static fn(array $a): string => trim((string)($a['id'] ?? $a['file_id'] ?? '')), $exact)));
    $suffix = $ids ? ' Use its attachment id instead: ' . implode(', ', array_slice($ids, 0, 8)) : '';
    throw new RuntimeException('More than one chat attachment is named ' . $ref . '.' . $suffix);
  }

  $folded = [];
  foreach ($attachments as $attachment) {
    if (strcasecmp((string)($attachment['name'] ?? ''), $ref) === 0) $folded[] = $attachment;
  }
  if (count($folded) === 1) return $folded[0];

  $available = [];
  foreach (array_reverse($attachments) as $attachment) {
    $name = trim((string)($attachment['name'] ?? ''));
    $id = trim((string)($attachment['id'] ?? $attachment['file_id'] ?? ''));
    if ($name === '') continue;
    $label = $name . ($id !== '' ? ' [' . $id . ']' : '');
    if (!in_array($label, $available, true)) $available[] = $label;
    if (count($available) >= 12) break;
  }
  throw new RuntimeException('Chat attachment not found: ' . $ref . ($available ? '. Available: ' . implode(', ', $available) : ''));
}

/** Materialize a chat attachment into a local readable file for workspace import. */
function llc_workspace_attachment_source(PDO $db, array $u, array $attachment): array {
  $uid = (string)($u['id'] ?? '');
  $name = trim((string)($attachment['name'] ?? 'attachment'));
  if ($name === '') $name = 'attachment';
  $cleanup = null;

  $fileId = trim((string)($attachment['file_id'] ?? ''));
  if ($fileId !== '') {
    $row = llc_file_owned_row($db, $uid, $fileId);
    if (!$row) throw new RuntimeException('Attached file is no longer available: ' . $name);
    $path = llc_file_path_from_row($row);
    if (!is_file($path)) throw new RuntimeException('Attached file is missing from storage: ' . $name);
    $storedName = trim((string)($row['original_name'] ?? ''));
    return ['path'=>$path, 'name'=>$storedName !== '' ? $storedName : $name, 'cleanup'=>null];
  }

  $dataUrl = (isset($attachment['data_url']) && is_string($attachment['data_url'])) ? trim((string)$attachment['data_url']) : '';
  if ($dataUrl !== '' && preg_match('~^data:[^;,]*(?:;[^;,=]+=[^;,]*)*;base64,(.*)$~is', $dataUrl, $m)) {
    $raw = base64_decode(preg_replace('/\s+/', '', (string)$m[1]), true);
    if (!is_string($raw)) throw new RuntimeException('Could not decode attached data: ' . $name);
    $tmpDir = llc_tmp_dir();
    if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) throw new RuntimeException('Could not create temporary directory');
    $tmp = $tmpDir . '/attachment_' . bin2hex(random_bytes(8));
    if (file_put_contents($tmp, $raw, LOCK_EX) === false) throw new RuntimeException('Could not materialize attached data: ' . $name);
    return ['path'=>$tmp, 'name'=>$name, 'cleanup'=>$tmp];
  }

  if (isset($attachment['text']) && is_string($attachment['text'])) {
    $tmpDir = llc_tmp_dir();
    if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) throw new RuntimeException('Could not create temporary directory');
    $tmp = $tmpDir . '/attachment_' . bin2hex(random_bytes(8));
    if (file_put_contents($tmp, (string)$attachment['text'], LOCK_EX) === false) throw new RuntimeException('Could not materialize attached text: ' . $name);
    return ['path'=>$tmp, 'name'=>$name, 'cleanup'=>$tmp];
  }

  // Compatibility for older chats that stored only an /uploads/ URL.
  $url = (isset($attachment['url']) && is_string($attachment['url'])) ? trim((string)$attachment['url']) : '';
  if ($url !== '') {
    $pathPart = parse_url($url, PHP_URL_PATH);
    if (is_string($pathPart) && str_contains($pathPart, '/uploads/')) {
      $candidate = llc_uploads_dir() . '/' . basename($pathPart);
      $realBase = realpath(llc_uploads_dir());
      $realCandidate = realpath($candidate);
      if ($realBase !== false && $realCandidate !== false && str_starts_with(str_replace('\\','/',$realCandidate), rtrim(str_replace('\\','/',$realBase), '/') . '/') && is_file($realCandidate)) {
        return ['path'=>$realCandidate, 'name'=>$name, 'cleanup'=>null];
      }
    }
  }

  throw new RuntimeException('This attachment has no importable stored data: ' . $name);
}

/** Copy one local file, or expand one ZIP, into an active writable workspace. */
function llc_workspace_import_local_file_result(PDO $db, array $ctx, string $sourcePath, string $sourceName, array $args): array {
  if (!is_file($sourcePath)) throw new RuntimeException('Attachment source file is missing');
  $id = (string)($ctx['id'] ?? '');
  if ($id === '') throw new RuntimeException('No active workspace');

  $targetDir = llc_workspace_normalize_rel((string)($args['target_dir'] ?? ''), true);
  $explicitPathRaw = trim((string)($args['path'] ?? ''));
  $replace = !empty($args['replace']);
  $sourceName = basename(str_replace('\\','/',$sourceName));
  if ($sourceName === '' || $sourceName === '.' || $sourceName === '..') $sourceName = 'attachment';

  $sourceSize = (int)(@filesize($sourcePath) ?: 0);
  $hardLimit = llc_upload_hard_limit_bytes($db);
  if ($sourceSize < 0 || $sourceSize > $hardLimit) throw new RuntimeException('Attachment exceeds the configured upload limit');

  $maxEntries = 5000;
  $maxExpandedBytes = 200 * 1024 * 1024;
  $isZip = strtolower(pathinfo($sourceName, PATHINFO_EXTENSION)) === 'zip';
  $written = [];
  $actualBytes = 0;

  if (!$isZip) {
    $rel = $explicitPathRaw !== ''
      ? llc_workspace_normalize_rel($explicitPathRaw)
      : llc_workspace_normalize_rel(($targetDir !== '' ? $targetDir . '/' : '') . $sourceName);
    llc_workspace_assert_no_symlink_path($id, $rel, true);
    $dest = llc_workspace_path($id, $rel);
    if (file_exists($dest) && !is_file($dest)) throw new RuntimeException('Import destination is not a regular file: ' . $rel);
    if (is_file($dest) && !$replace) throw new RuntimeException('File already exists: ' . $rel . '. Retry with replace=true only if replacing it is intended.');

    llc_workspace_mkdir_parent($id, $rel);
    $snapshotId = is_file($dest) ? llc_workspace_snapshot_file($ctx, $rel) : null;
    $tempDest = $dest . '.llc_import_' . bin2hex(random_bytes(4));
    $in = @fopen($sourcePath, 'rb');
    $out = @fopen($tempDest, 'wb');
    if (!is_resource($in) || !is_resource($out)) {
      if (is_resource($in)) fclose($in);
      if (is_resource($out)) fclose($out);
      @unlink($tempDest);
      throw new RuntimeException('Could not copy attachment into workspace: ' . $rel);
    }
    try {
      $copied = stream_copy_to_stream($in, $out, $maxExpandedBytes + 1);
      if ($copied === false || $copied > $maxExpandedBytes) throw new RuntimeException('Attachment exceeds the 200 MB workspace import limit');
    } finally {
      fclose($in); fclose($out);
    }
    if (!@rename($tempDest, $dest)) {
      if (is_file($dest) && !@unlink($dest)) { @unlink($tempDest); throw new RuntimeException('Could not replace workspace file: ' . $rel); }
      if (!@rename($tempDest, $dest)) { @unlink($tempDest); throw new RuntimeException('Could not finalize workspace file: ' . $rel); }
    }
    $written[] = ['path'=>$rel,'size'=>(int)(@filesize($dest) ?: 0),'snapshot_id'=>$snapshotId];
    llc_workspace_touch($db, $id);
    return ['ok'=>true,'files'=>$written,'count'=>1,'archives'=>0,'source_name'=>$sourceName];
  }

  if ($explicitPathRaw !== '') throw new RuntimeException('path is only valid for a single non-ZIP attachment; use target_dir when importing a ZIP');
  if (!class_exists('ZipArchive')) throw new RuntimeException('ZIP support is unavailable in this PHP installation (ZipArchive missing)');
  $zip = new ZipArchive();
  if ($zip->open($sourcePath) !== true) throw new RuntimeException('Could not open attached ZIP archive: ' . $sourceName);

  try {
    $entries = llc_workspace_zip_entries($zip);
    if (count($entries) > $maxEntries) throw new RuntimeException('ZIP contains too many entries (5000 max)');
    $plannedFiles = [];
    $plannedDirs = [];
    $plan = [];
    $plannedBytes = 0;

    $claimDir = static function(string $rel) use (&$plannedFiles, &$plannedDirs): void {
      if ($rel === '') return;
      $parts = explode('/', $rel);
      $cur = '';
      foreach ($parts as $part) {
        $cur = $cur === '' ? $part : ($cur . '/' . $part);
        $key = strtolower($cur);
        if (isset($plannedFiles[$key])) throw new RuntimeException('ZIP directory conflicts with a file destination: ' . $cur);
        $plannedDirs[$key] = $cur;
      }
    };
    $claimFile = static function(string $rel) use (&$plannedFiles, &$plannedDirs): void {
      $key = strtolower($rel);
      if (isset($plannedFiles[$key]) || isset($plannedDirs[$key])) throw new RuntimeException('ZIP contains conflicting destinations: ' . $rel);
      $plannedFiles[$key] = $rel;
      $parts = explode('/', $rel);
      array_pop($parts);
      $cur = '';
      foreach ($parts as $part) {
        $cur = $cur === '' ? $part : ($cur . '/' . $part);
        $dirKey = strtolower($cur);
        if (isset($plannedFiles[$dirKey])) throw new RuntimeException('ZIP file conflicts with a directory destination: ' . $cur);
        $plannedDirs[$dirKey] = $cur;
      }
    };

    foreach ($entries as $entry) {
      $entryPath = llc_workspace_normalize_rel((string)($entry['path'] ?? ''), true);
      if ($entryPath === '') continue;
      $rel = llc_workspace_normalize_rel(($targetDir !== '' ? $targetDir . '/' : '') . $entryPath, true);
      if (!empty($entry['dir'])) {
        $claimDir($rel);
        $plan[] = ['kind'=>'dir','path'=>$rel];
        continue;
      }
      $claimFile($rel);
      $entrySize = max(0, (int)($entry['size'] ?? 0));
      $plannedBytes += $entrySize;
      if ($plannedBytes > $maxExpandedBytes) throw new RuntimeException('ZIP contents expand beyond the 200 MB workspace limit');
      $plan[] = ['kind'=>'file','path'=>$rel,'entry_name'=>(string)$entry['name']];
    }

    foreach ($plannedDirs as $dirPath) {
      llc_workspace_assert_no_symlink_path($id, $dirPath, true);
      $dest = llc_workspace_path($id, $dirPath);
      if (file_exists($dest) && !is_dir($dest)) throw new RuntimeException('Directory destination is occupied by a file: ' . $dirPath);
    }
    foreach ($plan as $item) {
      if (($item['kind'] ?? '') === 'dir') continue;
      $rel = (string)$item['path'];
      llc_workspace_assert_no_symlink_path($id, $rel, true);
      $dest = llc_workspace_path($id, $rel);
      if (file_exists($dest) && !is_file($dest)) throw new RuntimeException('Import destination is not a regular file: ' . $rel);
      if (is_file($dest) && !$replace) throw new RuntimeException('File already exists: ' . $rel . '. Retry with replace=true only if replacing it is intended.');
    }

    foreach ($plan as $item) {
      $rel = (string)($item['path'] ?? '');
      if ($rel === '') continue;
      if (($item['kind'] ?? '') === 'dir') {
        $destDir = llc_workspace_path($id, $rel);
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) throw new RuntimeException('Could not create directory: ' . $rel);
        continue;
      }

      llc_workspace_mkdir_parent($id, $rel);
      $dest = llc_workspace_path($id, $rel);
      $snapshotId = is_file($dest) ? llc_workspace_snapshot_file($ctx, $rel) : null;
      $tempDest = $dest . '.llc_import_' . bin2hex(random_bytes(4));
      $in = $zip->getStream((string)$item['entry_name']);
      $out = @fopen($tempDest, 'wb');
      if (!is_resource($in) || !is_resource($out)) {
        if (is_resource($in)) fclose($in);
        if (is_resource($out)) fclose($out);
        @unlink($tempDest);
        throw new RuntimeException('Could not extract ZIP entry: ' . $rel);
      }
      try {
        $copied = stream_copy_to_stream($in, $out, ($maxExpandedBytes - $actualBytes) + 1);
        if ($copied === false) throw new RuntimeException('Could not extract ZIP entry: ' . $rel);
        $actualBytes += (int)$copied;
        if ($actualBytes > $maxExpandedBytes) throw new RuntimeException('ZIP contents exceed the 200 MB workspace limit');
      } finally {
        fclose($in); fclose($out);
      }
      if (!@rename($tempDest, $dest)) {
        if (is_file($dest) && !@unlink($dest)) { @unlink($tempDest); throw new RuntimeException('Could not replace workspace file: ' . $rel); }
        if (!@rename($tempDest, $dest)) { @unlink($tempDest); throw new RuntimeException('Could not finalize workspace file: ' . $rel); }
      }
      $written[] = ['path'=>$rel,'size'=>(int)(@filesize($dest) ?: 0),'snapshot_id'=>$snapshotId];
    }

    llc_workspace_touch($db, $id);
    return ['ok'=>true,'files'=>$written,'count'=>count($written),'archives'=>1,'source_name'=>$sourceName];
  } finally {
    try { $zip->close(); } catch (Throwable $_) {}
  }
}

function llc_workspace_import_attachment_result(PDO $db, array $u, array $ctx, array $args, array $chatMessages): array {
  $ref = trim((string)($args['attachment'] ?? ''));
  $attachment = llc_workspace_resolve_chat_attachment($chatMessages, $ref);
  $source = llc_workspace_attachment_source($db, $u, $attachment);
  $cleanup = isset($source['cleanup']) && is_string($source['cleanup']) ? $source['cleanup'] : null;
  try {
    $res = llc_workspace_import_local_file_result($db, $ctx, (string)$source['path'], (string)$source['name'], $args);
    $res['attachment'] = [
      'id'=>(string)($attachment['id'] ?? ''),
      'file_id'=>(string)($attachment['file_id'] ?? ''),
      'name'=>(string)($attachment['name'] ?? $source['name']),
    ];
    return $res;
  } finally {
    if ($cleanup !== null && is_file($cleanup)) @unlink($cleanup);
  }
}

function llc_download_filename_headers(string $filename): void {
  $filename = trim(str_replace(["\r","\n"], '', $filename));
  if ($filename === '') $filename = 'download';
  $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'download';
  header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
}

function llc_workspace_prune_empty_parents(string $workspaceId, string $rel): void {
  $root = rtrim(llc_workspace_project_dir($workspaceId), '/\\');
  $dir = dirname(llc_workspace_path($workspaceId, $rel));
  while ($dir !== $root && str_starts_with(str_replace('\\','/',$dir) . '/', str_replace('\\','/',$root) . '/')) {
    if (is_link($dir) || !is_dir($dir)) break;
    $items = @scandir($dir);
    if (!is_array($items) || count(array_diff($items, ['.','..'])) > 0) break;
    if (!@rmdir($dir)) break;
    $dir = dirname($dir);
  }
}

function llc_workspace_file_delete(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $j = llc_read_json();
  $id = (string)($j['id'] ?? '');
  $row = llc_workspace_row($db, $u, $id);
  $rel = llc_workspace_normalize_rel((string)($j['path'] ?? ''));
  llc_workspace_assert_no_symlink_path($id, $rel, true);
  $file = llc_workspace_path($id, $rel);
  if (!is_file($file)) llc_json(['error'=>'File not found'], 404);
  $ctx = ['id'=>$id,'name'=>(string)$row['name'],'access'=>'write','root'=>llc_workspace_project_dir($id)];
  $snapshotId = llc_workspace_snapshot_file($ctx, $rel);
  if (!@unlink($file)) throw new RuntimeException('Could not delete file');
  llc_workspace_prune_empty_parents($id, $rel);
  llc_workspace_touch($db, $id);
  llc_json(['ok'=>true,'path'=>$rel,'deleted'=>true,'snapshot_id'=>$snapshotId]);
}

function llc_workspace_file_download(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $id = (string)($_GET['id'] ?? '');
  llc_workspace_row($db, $u, $id);
  $rel = llc_workspace_normalize_rel((string)($_GET['path'] ?? ''));
  llc_workspace_assert_no_symlink_path($id, $rel, true);
  $file = llc_workspace_path($id, $rel);
  if (!is_file($file)) llc_json(['error'=>'File not found'], 404);
  $mime = function_exists('mime_content_type') ? (string)(@mime_content_type($file) ?: '') : '';
  header('Content-Type: ' . ($mime !== '' ? $mime : 'application/octet-stream'));
  header('Content-Length: ' . (string)((int)(@filesize($file) ?: 0)));
  header('Cache-Control: private, no-store');
  llc_download_filename_headers(basename($rel));
  readfile($file);
  exit;
}

function llc_workspace_export(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $id = (string)($_GET['id'] ?? '');
  $row = llc_workspace_row($db, $u, $id);
  if (!class_exists('ZipArchive')) llc_json(['error'=>'ZIP export is unavailable in this PHP installation (ZipArchive missing)'], 501);

  $relRaw = trim((string)($_GET['path'] ?? ''));
  $rel = llc_workspace_normalize_rel($relRaw, true);
  if ($rel !== '') llc_workspace_assert_no_symlink_path($id, $rel, true);
  $sourceRoot = llc_workspace_path($id, $rel, true);
  if (!is_dir($sourceRoot)) {
    if ($rel !== '' && is_file($sourceRoot)) llc_json(['error'=>'ZIP export path must be a directory'], 422);
    llc_json(['error'=>$rel === '' ? 'Workspace directory not found' : 'Directory not found: ' . $rel], 404);
  }

  $tmpDir = llc_tmp_dir();
  if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) throw new RuntimeException('Could not create temporary export directory');
  $zipPath = $tmpDir . '/workspace_' . bin2hex(random_bytes(8)) . '.zip';
  $zip = new ZipArchive();
  if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create workspace ZIP');
  $sourceRootNorm = rtrim(str_replace('\\','/',$sourceRoot), '/');
  try {
    $it = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $f) {
      if ($f->isLink()) continue;
      $abs = str_replace('\\','/',$f->getPathname());
      $entry = str_starts_with($abs, $sourceRootNorm . '/') ? substr($abs, strlen($sourceRootNorm) + 1) : $f->getFilename();
      $entry = llc_workspace_normalize_rel($entry, true);
      if ($entry === '') continue;
      if ($f->isDir()) {
        if (!$zip->addEmptyDir($entry)) throw new RuntimeException('Could not add directory to ZIP: ' . $entry);
      } elseif ($f->isFile()) {
        if (!$zip->addFile($f->getPathname(), $entry)) throw new RuntimeException('Could not add file to ZIP: ' . $entry);
      }
    }
    if (!$zip->close()) throw new RuntimeException('Could not finalize workspace ZIP');
  } catch (Throwable $e) {
    try { @$zip->close(); } catch (Throwable $_) {}
    @unlink($zipPath);
    throw $e;
  }

  $name = $rel === ''
    ? llc_workspace_clean_name((string)$row['name'])
    : llc_workspace_clean_name(basename($rel));
  header('Content-Type: application/zip');
  header('Content-Length: ' . (string)((int)(@filesize($zipPath) ?: 0)));
  header('Cache-Control: private, no-store');
  llc_download_filename_headers($name . '.zip');
  readfile($zipPath);
  @unlink($zipPath);
  exit;
}

function llc_workspace_delete(): void {
  $db = llc_db();
  $u = llc_require_user($db);
  $j = llc_read_json();
  $id = (string)($j['id'] ?? '');
  llc_workspace_row($db, $u, $id);
  $st = $db->prepare('DELETE FROM workspaces WHERE id=? AND user_id=?');
  $st->execute([$id, (string)$u['id']]);
  llc_workspace_remove_tree(llc_workspace_base_dir($id));
  llc_json(['ok'=>true, 'id'=>$id]);
}

function llc_workspace_tool_create_result(PDO $db, array $u, array &$ctx, array $args): array {
  $requested = trim((string)($args['name'] ?? ''));
  if ($requested === '') $requested = 'Untitled workspace';
  $workspace = llc_workspace_create_record($db, $u, $requested);
  $access = in_array((string)($ctx['access'] ?? 'write'), ['read','write'], true) ? (string)$ctx['access'] : 'write';
  $strategy = in_array((string)($ctx['strategy'] ?? 'efficient'), ['standard','efficient'], true) ? (string)$ctx['strategy'] : 'efficient';
  $ctx = [
    'id'=>(string)$workspace['id'],
    'name'=>(string)$workspace['name'],
    'access'=>$access,
    'strategy'=>$strategy,
    'root'=>llc_workspace_project_dir((string)$workspace['id']),
  ];
  $update = [
    'id'=>$ctx['id'],
    'name'=>$ctx['name'],
    'access'=>$ctx['access'],
    'strategy'=>$ctx['strategy'],
    'code_workspace'=>true,
  ];
  llc_sse_send(['type'=>'workspace_update','workspace'=>$update]);
  return ['ok'=>true,'workspace'=>$update,'file_count'=>0];
}

function llc_workspace_tool_list_result(PDO $db, array $u, ?array $ctx): array {
  return [
    'ok'=>true,
    'active_workspace_id'=>(string)($ctx['id'] ?? ''),
    'workspaces'=>llc_workspace_list_items($db, $u),
  ];
}

function llc_workspace_tool_select_result(PDO $db, array $u, array &$ctx, array $args): array {
  $requestedId = trim((string)($args['id'] ?? ''));
  $requestedName = trim((string)($args['name'] ?? ''));
  if ($requestedId === '' && $requestedName === '') throw new RuntimeException('workspace_select: provide an exact workspace name or id');

  $items = llc_workspace_list_items($db, $u);
  $matches = [];
  if ($requestedId !== '') {
    foreach ($items as $item) if ((string)($item['id'] ?? '') === $requestedId) $matches[] = $item;
  } else {
    foreach ($items as $item) if ((string)($item['name'] ?? '') === $requestedName) $matches[] = $item;
    if (!$matches) {
      foreach ($items as $item) if (strcasecmp((string)($item['name'] ?? ''), $requestedName) === 0) $matches[] = $item;
    }
  }

  if (count($matches) !== 1) {
    $candidates = [];
    if ($requestedName !== '') {
      foreach ($items as $item) {
        $name = (string)($item['name'] ?? '');
        if ($name !== '' && stripos($name, $requestedName) !== false) $candidates[] = $item;
        if (count($candidates) >= 12) break;
      }
    }
    if (count($matches) > 1) $candidates = $matches;
    return [
      'ok'=>false,
      'error'=>count($matches) > 1 ? 'Workspace name is ambiguous' : 'Workspace not found',
      'query'=>$requestedId !== '' ? $requestedId : $requestedName,
      'candidates'=>$candidates,
    ];
  }

  $selected = $matches[0];
  $id = (string)$selected['id'];
  $ctx = [
    'id'=>$id,
    'name'=>(string)$selected['name'],
    'access'=>in_array((string)($ctx['access'] ?? 'write'), ['read','write'], true) ? (string)$ctx['access'] : 'write',
    'strategy'=>in_array((string)($ctx['strategy'] ?? 'efficient'), ['standard','efficient'], true) ? (string)$ctx['strategy'] : 'efficient',
    'root'=>llc_workspace_project_dir($id),
  ];
  $update = [
    'id'=>$ctx['id'],
    'name'=>$ctx['name'],
    'access'=>$ctx['access'],
    'strategy'=>$ctx['strategy'],
    'code_workspace'=>true,
  ];
  llc_sse_send(['type'=>'workspace_update','workspace'=>$update]);
  return ['ok'=>true,'workspace'=>$update,'file_count'=>(int)($selected['file_count'] ?? 0)];
}

function llc_workspace_tool_download_result(array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, false);
  $id = (string)$ctx['id'];
  $relRaw = trim((string)($args['path'] ?? ''));
  if ($relRaw === '') {
    if (!class_exists('ZipArchive')) throw new RuntimeException('ZIP export is unavailable in this PHP installation (ZipArchive missing)');
    $filename = llc_workspace_clean_name((string)($ctx['name'] ?? 'workspace')) . '.zip';
    $url = 'api.php?action=workspace_export&id=' . rawurlencode($id);
    $attachment = [
      'id'=>'att_' . bin2hex(random_bytes(5)),
      'type'=>'file',
      'name'=>$filename,
      'mime'=>'application/zip',
      'size'=>0,
      'url'=>$url,
      'generated'=>true,
      'source'=>'workspace',
      'workspace_id'=>$id,
      'workspace_export'=>true,
    ];
    llc_sse_send(['type'=>'attachment','attachment'=>$attachment]);
    return ['ok'=>true,'kind'=>'workspace_zip','name'=>$filename,'url'=>$url,'note'=>'Workspace ZIP download attached to the assistant message.'];
  }

  $rel = llc_workspace_normalize_rel($relRaw);
  llc_workspace_assert_no_symlink_path($id, $rel, true);
  $target = llc_workspace_path($id, $rel);

  if (is_dir($target)) {
    if (!class_exists('ZipArchive')) throw new RuntimeException('ZIP export is unavailable in this PHP installation (ZipArchive missing)');
    $filename = llc_workspace_clean_name(basename($rel)) . '.zip';
    $url = 'api.php?action=workspace_export&id=' . rawurlencode($id) . '&path=' . rawurlencode($rel);
    $attachment = [
      'id'=>'att_' . bin2hex(random_bytes(5)),
      'type'=>'file',
      'name'=>$filename,
      'mime'=>'application/zip',
      'size'=>0,
      'url'=>$url,
      'generated'=>true,
      'source'=>'workspace',
      'workspace_id'=>$id,
      'workspace_path'=>$rel,
      'workspace_export'=>true,
      'workspace_export_scope'=>'directory',
    ];
    llc_sse_send(['type'=>'attachment','attachment'=>$attachment]);
    return ['ok'=>true,'kind'=>'workspace_zip','path'=>$rel,'scope'=>'directory','name'=>$filename,'url'=>$url,'note'=>'Directory ZIP download attached to the assistant message.'];
  }

  if (!is_file($target)) throw new RuntimeException('File or directory not found: ' . $rel);
  $mime = function_exists('mime_content_type') ? (string)(@mime_content_type($target) ?: '') : '';
  if ($mime === '') $mime = 'application/octet-stream';
  $url = 'api.php?action=workspace_file_download&id=' . rawurlencode($id) . '&path=' . rawurlencode($rel);
  $attachment = [
    'id'=>'att_' . bin2hex(random_bytes(5)),
    'type'=>'file',
    'name'=>basename($rel),
    'mime'=>$mime,
    'size'=>(int)(@filesize($target) ?: 0),
    'url'=>$url,
    'generated'=>true,
    'source'=>'workspace',
    'workspace_id'=>$id,
    'workspace_path'=>$rel,
  ];
  llc_sse_send(['type'=>'attachment','attachment'=>$attachment]);
  return ['ok'=>true,'kind'=>'file','path'=>$rel,'name'=>basename($rel),'size'=>$attachment['size'],'mime'=>$mime,'url'=>$url,'note'=>'File download attached to the assistant message.'];
}

function llc_workspace_context_from_request(PDO $db, array $u, array $j): ?array {
  if (empty($j['webtools']['code_workspace'])) return null;
  $w = (isset($j['workspace']) && is_array($j['workspace'])) ? $j['workspace'] : [];
  $access = strtolower(trim((string)($w['access'] ?? $j['webtools']['workspace_access'] ?? 'write')));
  if (!in_array($access, ['read','write'], true)) $access = 'write';
  $strategy = strtolower(trim((string)($w['strategy'] ?? $j['webtools']['workspace_strategy'] ?? 'efficient')));
  if (!in_array($strategy, ['standard','efficient'], true)) $strategy = 'efficient';
  $id = trim((string)($w['id'] ?? $j['webtools']['workspace_id'] ?? ''));
  if ($id === '') {
    return [
      'id'=>'',
      'name'=>'',
      'access'=>$access,
      'strategy'=>$strategy,
      'root'=>'',
    ];
  }
  $row = llc_workspace_row($db, $u, $id);
  return [
    'id'=>(string)$row['id'],
    'name'=>(string)$row['name'],
    'access'=>$access,
    'strategy'=>$strategy,
    'root'=>llc_workspace_project_dir((string)$row['id']),
  ];
}

function llc_workspace_require_context(?array $ctx, bool $write = false): array {
  if (!$ctx || empty($ctx['id'])) throw new RuntimeException('No active code workspace');
  if ($write && (($ctx['access'] ?? 'write') !== 'write')) throw new RuntimeException('Workspace is read-only for this chat');
  return $ctx;
}

function llc_workspace_is_binary(string $path): bool {
  $h = @fopen($path, 'rb');
  if (!is_resource($h)) return false;
  $sample = fread($h, 4096);
  fclose($h);
  return is_string($sample) && str_contains($sample, "\0");
}

function llc_workspace_glob_match(string $pattern, string $path): bool {
  $pattern = trim(str_replace('\\','/',$pattern));
  if ($pattern === '') return true;
  $target = str_contains($pattern, '/') ? $path : basename($path);
  $rx = preg_quote($pattern, '~');
  $rx = str_replace(['\\*\\*','\\*','\\?'], ['.*','[^/]*','[^/]'], $rx);
  return (bool)preg_match('~^' . $rx . '$~i', $target);
}

function llc_workspace_is_ignored_dir(string $name): bool {
  return in_array(strtolower($name), ['.git','node_modules','vendor','.cache','__pycache__','.venv','venv'], true);
}

function llc_workspace_tree_result(array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, false);
  $workspaceId = (string)$ctx['id'];
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''), true);
  $depth = max(1, min(12, (int)($args['depth'] ?? 4)));
  $maxEntries = max(1, min(1000, (int)($args['max_entries'] ?? 300)));
  $includeIgnored = !empty($args['include_ignored']);
  $start = llc_workspace_path($workspaceId, $rel, true);
  llc_workspace_assert_no_symlink_path($workspaceId, $rel, true);
  if (!is_dir($start)) throw new RuntimeException('Directory not found: ' . ($rel ?: '.'));
  $items = [];
  $walk = function(string $dir, string $baseRel, int $level) use (&$walk, &$items, $depth, $maxEntries, $includeIgnored): void {
    if ($level > $depth || count($items) >= $maxEntries) return;
    $names = @scandir($dir);
    if (!is_array($names)) return;
    $dirs = []; $files = [];
    foreach ($names as $name) {
      if ($name === '.' || $name === '..') continue;
      $abs = $dir . '/' . $name;
      if (is_link($abs)) continue;
      if (is_dir($abs)) {
        if (!$includeIgnored && llc_workspace_is_ignored_dir($name)) continue;
        $dirs[] = $name;
      } else if (is_file($abs)) $files[] = $name;
    }
    natcasesort($dirs); natcasesort($files);
    foreach (array_merge($dirs, $files) as $name) {
      if (count($items) >= $maxEntries) return;
      $abs = $dir . '/' . $name;
      $itemRel = ltrim($baseRel . '/' . $name, '/');
      if (is_dir($abs)) {
        $items[] = ['path'=>$itemRel,'type'=>'directory'];
        $walk($abs, $itemRel, $level + 1);
      } else {
        $items[] = ['path'=>$itemRel,'type'=>'file','size'=>(int)(@filesize($abs) ?: 0)];
      }
    }
  };
  $walk($start, $rel, 1);
  return ['ok'=>true,'workspace'=>['id'=>$ctx['id'],'name'=>$ctx['name'],'access'=>$ctx['access']], 'path'=>$rel, 'items'=>$items, 'truncated'=>count($items) >= $maxEntries];
}

function llc_workspace_search_result(array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, false);
  $workspaceId = (string)$ctx['id'];
  $query = (string)($args['query'] ?? '');
  if ($query === '') throw new RuntimeException('workspace_search: missing query');
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''), true);
  $regex = !empty($args['regex']);
  $caseSensitive = !empty($args['case_sensitive']);
  $include = trim((string)($args['include'] ?? ''));
  $maxMatches = max(1, min(300, (int)($args['max_matches'] ?? 80)));
  $includeIgnored = !empty($args['include_ignored']);
  $root = llc_workspace_path($workspaceId, $rel, true);
  llc_workspace_assert_no_symlink_path($workspaceId, $rel, true);
  if (!is_dir($root) && !is_file($root)) throw new RuntimeException('Search path not found');
  $pattern = null;
  if ($regex) {
    $flags = 'u' . ($caseSensitive ? '' : 'i');
    $pattern = '~' . str_replace('~', '\\~', $query) . '~' . $flags;
    if (@preg_match($pattern, '') === false) throw new RuntimeException('Invalid regular expression');
  }
  $matches = [];
  $scanFile = function(string $file, string $fileRel) use (&$matches, $maxMatches, $query, $regex, $caseSensitive, $pattern, $include): void {
    if (count($matches) >= $maxMatches) return;
    if ($include !== '' && !llc_workspace_glob_match($include, $fileRel)) return;
    $size = (int)(@filesize($file) ?: 0);
    if ($size > 5 * 1024 * 1024 || llc_workspace_is_binary($file)) return;
    $h = @fopen($file, 'rb');
    if (!is_resource($h)) return;
    $lineNo = 0;
    while (($line = fgets($h)) !== false) {
      $lineNo++;
      $hit = $regex ? (bool)preg_match($pattern, $line) : ($caseSensitive ? str_contains($line, $query) : stripos($line, $query) !== false);
      if (!$hit) continue;
      $snippet = rtrim($line, "\r\n");
      if (strlen($snippet) > 1200) $snippet = substr($snippet, 0, 1200) . '…';
      $matches[] = ['path'=>$fileRel,'line'=>$lineNo,'text'=>$snippet];
      if (count($matches) >= $maxMatches) break;
    }
    fclose($h);
  };
  if (is_file($root)) {
    $scanFile($root, $rel);
  } else {
    $dirIt = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    $filterIt = new RecursiveCallbackFilterIterator($dirIt, function($current) use ($includeIgnored) {
      if ($current->isLink()) return false;
      if ($current->isDir() && !$includeIgnored && llc_workspace_is_ignored_dir($current->getFilename())) return false;
      return true;
    });
    $it = new RecursiveIteratorIterator($filterIt);
    $rootNorm = rtrim(str_replace('\\','/',$root), '/');
    foreach ($it as $f) {
      if (count($matches) >= $maxMatches) break;
      if ($f->isLink() || !$f->isFile()) continue;
      $abs = $f->getPathname();
      $absNorm = str_replace('\\','/',$abs);
      $subPath = str_starts_with($absNorm, $rootNorm . '/') ? substr($absNorm, strlen($rootNorm) + 1) : basename($absNorm);
      $fileRel = ltrim($rel . '/' . $subPath, '/');
      $scanFile($abs, $fileRel);
    }
  }
  return ['ok'=>true,'query'=>$query,'regex'=>$regex,'matches'=>$matches,'truncated'=>count($matches) >= $maxMatches];
}

function llc_workspace_read_result(array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, false);
  $workspaceId = (string)$ctx['id'];
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  llc_workspace_assert_no_symlink_path($workspaceId, $rel, true);
  $file = llc_workspace_path($workspaceId, $rel);
  if (!is_file($file)) throw new RuntimeException('File not found: ' . $rel);
  if (llc_workspace_is_binary($file)) throw new RuntimeException('Binary files cannot be read as text');
  $size = (int)(@filesize($file) ?: 0);
  if ($size > 5 * 1024 * 1024) throw new RuntimeException('File is too large to read (5 MB max)');
  $start = max(1, (int)($args['start_line'] ?? 1));
  $end = max($start, (int)($args['end_line'] ?? ($start + 399)));
  if (($end - $start + 1) > 1000) $end = $start + 999;
  $h = @fopen($file, 'rb');
  if (!is_resource($h)) throw new RuntimeException('Could not read file');
  $lineNo = 0; $lastReturned = 0; $out = []; $outBytes = 0; $truncated = false;
  while (($line = fgets($h)) !== false) {
    $lineNo++;
    if ($lineNo < $start) continue;
    if ($lineNo > $end) { $truncated = true; break; }
    $line = rtrim($line, "\r\n");
    if (strlen($line) > 12000) $line = substr($line, 0, 12000) . '…';
    $rendered = $lineNo . ': ' . $line;
    $out[] = $rendered;
    $outBytes += strlen($rendered) + 1;
    $lastReturned = $lineNo;
    if ($outBytes > 120000) { $truncated = true; break; }
  }
  fclose($h);
  return ['ok'=>true,'path'=>$rel,'start_line'=>$start,'end_line'=>$lastReturned,'sha256'=>hash_file('sha256',$file),'size'=>$size,'content'=>implode("\n",$out),'truncated'=>$truncated];
}

function llc_workspace_validate_snapshot_id(string $snapshotId): string {
  $snapshotId = trim($snapshotId);
  if (!preg_match('/^snap_\d{8}_\d{6}_[A-Za-z0-9]+$/', $snapshotId)) throw new RuntimeException('Invalid snapshot id');
  return $snapshotId;
}

function llc_workspace_snapshot_created_at(string $snapshotId): ?string {
  if (!preg_match('/^snap_(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})_/', $snapshotId, $m)) return null;
  return $m[1] . '-' . $m[2] . '-' . $m[3] . 'T' . $m[4] . ':' . $m[5] . ':' . $m[6] . 'Z';
}

function llc_workspace_snapshot_file_path(string $workspaceId, string $snapshotId, string $rel): string {
  $snapshotId = llc_workspace_validate_snapshot_id($snapshotId);
  $rel = llc_workspace_normalize_rel($rel);
  $root = llc_workspace_snapshots_dir($workspaceId) . '/' . $snapshotId;
  if (!is_dir($root) || is_link($root)) throw new RuntimeException('Snapshot not found: ' . $snapshotId);
  $cur = $root;
  foreach (explode('/', $rel) as $part) {
    $cur .= '/' . $part;
    if (is_link($cur)) throw new RuntimeException('Symbolic links are not allowed in workspace snapshots');
  }
  return $cur;
}

function llc_workspace_snapshot_files(string $snapshotDir): array {
  if (!is_dir($snapshotDir) || is_link($snapshotDir)) return [];
  $out = [];
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($snapshotDir, FilesystemIterator::SKIP_DOTS));
  $root = rtrim(str_replace('\\', '/', $snapshotDir), '/');
  foreach ($it as $f) {
    if ($f->isLink() || !$f->isFile()) continue;
    $abs = str_replace('\\', '/', $f->getPathname());
    $rel = str_starts_with($abs, $root . '/') ? substr($abs, strlen($root) + 1) : $f->getFilename();
    try { $rel = llc_workspace_normalize_rel($rel); } catch (Throwable $e) { continue; }
    $out[] = ['path'=>$rel, 'size'=>(int)($f->getSize() ?: 0)];
  }
  usort($out, fn($a,$b) => strnatcasecmp((string)$a['path'], (string)$b['path']));
  return $out;
}

function llc_workspace_snapshots_result(array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, false);
  $workspaceId = (string)$ctx['id'];
  $filter = llc_workspace_normalize_rel((string)($args['path'] ?? ''), true);
  $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
  $dir = llc_workspace_snapshots_dir($workspaceId);
  $items = @scandir($dir);
  if (!is_array($items)) return ['ok'=>true,'path'=>$filter,'snapshots'=>[],'truncated'=>false];
  $ids = [];
  foreach ($items as $item) {
    if (!str_starts_with($item, 'snap_')) continue;
    $snapDir = $dir . '/' . $item;
    if (!is_dir($snapDir) || is_link($snapDir)) continue;
    try { llc_workspace_validate_snapshot_id($item); } catch (Throwable $e) { continue; }
    $ids[] = $item;
  }
  rsort($ids, SORT_STRING);
  $out = [];
  $matched = 0;
  foreach ($ids as $snapshotId) {
    $snapDir = $dir . '/' . $snapshotId;
    foreach (llc_workspace_snapshot_files($snapDir) as $file) {
      if ($filter !== '' && (string)$file['path'] !== $filter) continue;
      $matched++;
      if (count($out) >= $limit) continue;
      $out[] = [
        'snapshot_id'=>$snapshotId,
        'created_at'=>llc_workspace_snapshot_created_at($snapshotId),
        'path'=>(string)$file['path'],
        'size'=>(int)$file['size'],
      ];
    }
  }
  return ['ok'=>true,'path'=>$filter,'snapshots'=>$out,'truncated'=>$matched > count($out)];
}

function llc_workspace_read_text_file_result(string $file, string $rel, int $start, int $end, array $extra = []): array {
  if (!is_file($file) || is_link($file)) throw new RuntimeException('File not found: ' . $rel);
  if (llc_workspace_is_binary($file)) throw new RuntimeException('Binary files cannot be read as text');
  $size = (int)(@filesize($file) ?: 0);
  if ($size > 5 * 1024 * 1024) throw new RuntimeException('File is too large to read (5 MB max)');
  $start = max(1, $start);
  $end = max($start, $end);
  if (($end - $start + 1) > 1000) $end = $start + 999;
  $h = @fopen($file, 'rb');
  if (!is_resource($h)) throw new RuntimeException('Could not read file');
  $lineNo = 0; $lastReturned = 0; $out = []; $outBytes = 0; $truncated = false;
  while (($line = fgets($h)) !== false) {
    $lineNo++;
    if ($lineNo < $start) continue;
    if ($lineNo > $end) { $truncated = true; break; }
    $line = rtrim($line, "\r\n");
    if (strlen($line) > 12000) $line = substr($line, 0, 12000) . '…';
    $rendered = $lineNo . ': ' . $line;
    $out[] = $rendered;
    $outBytes += strlen($rendered) + 1;
    $lastReturned = $lineNo;
    if ($outBytes > 120000) { $truncated = true; break; }
  }
  fclose($h);
  return $extra + ['ok'=>true,'path'=>$rel,'start_line'=>$start,'end_line'=>$lastReturned,'sha256'=>hash_file('sha256',$file),'size'=>$size,'content'=>implode("\n",$out),'truncated'=>$truncated];
}

function llc_workspace_snapshot_read_result(array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, false);
  $workspaceId = (string)$ctx['id'];
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  $snapshotId = llc_workspace_validate_snapshot_id((string)($args['snapshot_id'] ?? ''));
  $file = llc_workspace_snapshot_file_path($workspaceId, $snapshotId, $rel);
  $start = max(1, (int)($args['start_line'] ?? 1));
  $end = max($start, (int)($args['end_line'] ?? ($start + 399)));
  return llc_workspace_read_text_file_result($file, $rel, $start, $end, ['snapshot_id'=>$snapshotId]);
}

function llc_workspace_diff_split_lines(string $content): array {
  if ($content === '') return [];
  $content = str_replace("\r\n", "\n", str_replace("\r", "\n", $content));
  $lines = explode("\n", $content);
  if (str_ends_with($content, "\n")) array_pop($lines);
  return $lines;
}

function llc_workspace_myers_diff_ops(array $a, array $b, int $maxEditDistance = 800): array {
  $n = count($a); $m = count($b);
  $maxEditDistance = max(1, min(2000, $maxEditDistance));
  if ($n === 0) return array_map(fn($line) => ['type'=>'+','line'=>$line], $b);
  if ($m === 0) return array_map(fn($line) => ['type'=>'-','line'=>$line], $a);
  $max = $n + $m;
  $v = [1 => 0];
  $trace = [];
  $endD = 0;
  for ($d = 0; $d <= $max; $d++) {
    if ($d > $maxEditDistance) throw new RuntimeException('Files differ too extensively for a compact workspace diff; inspect the relevant snapshot/current ranges directly instead');
    $next = [];
    for ($k = -$d; $k <= $d; $k += 2) {
      $left = $v[$k - 1] ?? PHP_INT_MIN;
      $right = $v[$k + 1] ?? PHP_INT_MIN;
      if ($k === -$d || ($k !== $d && $left < $right)) $x = max(0, $right);
      else $x = max(0, $left + 1);
      $y = $x - $k;
      while ($x < $n && $y < $m && $y >= 0 && $a[$x] === $b[$y]) { $x++; $y++; }
      $next[$k] = $x;
      if ($x >= $n && $y >= $m) {
        $trace[] = $next;
        $endD = $d;
        break 2;
      }
    }
    $trace[] = $next;
    $v = $next;
  }
  $x = $n; $y = $m; $ops = [];
  for ($d = $endD; $d > 0; $d--) {
    $prev = $trace[$d - 1] ?? [];
    $k = $x - $y;
    $left = $prev[$k - 1] ?? PHP_INT_MIN;
    $right = $prev[$k + 1] ?? PHP_INT_MIN;
    if ($k === -$d || ($k !== $d && $left < $right)) $prevK = $k + 1;
    else $prevK = $k - 1;
    $prevX = max(0, (int)($prev[$prevK] ?? 0));
    $prevY = $prevX - $prevK;
    while ($x > $prevX && $y > $prevY) {
      $ops[] = ['type'=>' ','line'=>$a[$x - 1]];
      $x--; $y--;
    }
    if ($x === $prevX) {
      if ($y > 0) { $ops[] = ['type'=>'+','line'=>$b[$y - 1]]; $y--; }
    } else {
      if ($x > 0) { $ops[] = ['type'=>'-','line'=>$a[$x - 1]]; $x--; }
    }
  }
  while ($x > 0 && $y > 0) {
    $ops[] = ['type'=>' ','line'=>$a[$x - 1]];
    $x--; $y--;
  }
  while ($x > 0) { $ops[] = ['type'=>'-','line'=>$a[$x - 1]]; $x--; }
  while ($y > 0) { $ops[] = ['type'=>'+','line'=>$b[$y - 1]]; $y--; }
  return array_reverse($ops);
}

function llc_workspace_unified_diff(array $ops, string $fromLabel, string $toLabel, int $contextLines = 3, int $maxBytes = 120000): array {
  $contextLines = max(0, min(12, $contextLines));
  $records = [];
  $old = 1; $new = 1; $added = 0; $removed = 0;
  foreach ($ops as $op) {
    $type = (string)($op['type'] ?? ' ');
    $line = (string)($op['line'] ?? '');
    $record = ['type'=>$type,'line'=>$line,'old_before'=>$old,'new_before'=>$new,'old_line'=>null,'new_line'=>null];
    if ($type === ' ') { $record['old_line']=$old++; $record['new_line']=$new++; }
    elseif ($type === '-') { $record['old_line']=$old++; $removed++; }
    elseif ($type === '+') { $record['new_line']=$new++; $added++; }
    $records[] = $record;
  }
  $changes = [];
  foreach ($records as $i=>$r) if ($r['type'] !== ' ') $changes[] = $i;
  $header = '--- ' . $fromLabel . "\n" . '+++ ' . $toLabel . "\n";
  if (empty($changes)) return ['diff'=>$header, 'added_lines'=>0, 'removed_lines'=>0, 'truncated'=>false, 'changed'=>false];
  $ranges = [];
  foreach ($changes as $idx) {
    $start = max(0, $idx - $contextLines);
    $end = min(count($records) - 1, $idx + $contextLines);
    if (!empty($ranges) && $start <= $ranges[count($ranges)-1][1] + 1) $ranges[count($ranges)-1][1] = max($ranges[count($ranges)-1][1], $end);
    else $ranges[] = [$start,$end];
  }
  $out = $header; $truncated = false;
  foreach ($ranges as [$start,$end]) {
    $slice = array_slice($records, $start, $end - $start + 1);
    $oldCount = 0; $newCount = 0;
    foreach ($slice as $r) { if ($r['type'] !== '+') $oldCount++; if ($r['type'] !== '-') $newCount++; }
    $first = $slice[0];
    $oldStart = (int)$first['old_before'];
    $newStart = (int)$first['new_before'];
    if ($oldCount === 0) $oldStart = max(0, $oldStart - 1);
    if ($newCount === 0) $newStart = max(0, $newStart - 1);
    $chunk = '@@ -' . $oldStart . ',' . $oldCount . ' +' . $newStart . ',' . $newCount . " @@\n";
    foreach ($slice as $r) {
      $line = (string)$r['line'];
      if (strlen($line) > 12000) $line = substr($line, 0, 12000) . '…';
      $chunk .= $r['type'] . $line . "\n";
    }
    if (strlen($out) + strlen($chunk) > $maxBytes) { $truncated = true; break; }
    $out .= $chunk;
  }
  return ['diff'=>rtrim($out, "\n"), 'added_lines'=>$added, 'removed_lines'=>$removed, 'truncated'=>$truncated, 'changed'=>true];
}

function llc_workspace_diff_read_file(string $file, string $label): string {
  if (!is_file($file) || is_link($file)) throw new RuntimeException('File not found for diff: ' . $label);
  if (llc_workspace_is_binary($file)) throw new RuntimeException('Binary files cannot be diffed as text');
  $size = (int)(@filesize($file) ?: 0);
  if ($size > 1024 * 1024) throw new RuntimeException('File is too large to diff (1 MB max)');
  $content = file_get_contents($file);
  if (!is_string($content)) throw new RuntimeException('Could not read file for diff');
  return $content;
}

function llc_workspace_diff_result(array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, false);
  $workspaceId = (string)$ctx['id'];
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  $baseId = llc_workspace_validate_snapshot_id((string)($args['snapshot_id'] ?? ''));
  $compareRaw = trim((string)($args['compare_snapshot_id'] ?? ''));
  $compareId = $compareRaw !== '' ? llc_workspace_validate_snapshot_id($compareRaw) : null;
  $baseFile = llc_workspace_snapshot_file_path($workspaceId, $baseId, $rel);
  $baseContent = llc_workspace_diff_read_file($baseFile, $baseId . '/' . $rel);
  if ($compareId !== null) {
    $compareFile = llc_workspace_snapshot_file_path($workspaceId, $compareId, $rel);
    $compareContent = llc_workspace_diff_read_file($compareFile, $compareId . '/' . $rel);
    $toLabel = $compareId . '/' . $rel;
  } else {
    llc_workspace_assert_no_symlink_path($workspaceId, $rel, true);
    $compareFile = llc_workspace_path($workspaceId, $rel);
    if (is_file($compareFile)) {
      $compareContent = llc_workspace_diff_read_file($compareFile, 'current/' . $rel);
    } elseif (!file_exists($compareFile)) {
      $compareContent = '';
    } else {
      throw new RuntimeException('Current path is not a regular file: ' . $rel);
    }
    $toLabel = 'current/' . $rel;
  }
  $a = llc_workspace_diff_split_lines($baseContent);
  $b = llc_workspace_diff_split_lines($compareContent);
  if (count($a) + count($b) > 12000) throw new RuntimeException('File has too many lines to diff safely (12,000 combined line limit)');
  $ops = llc_workspace_myers_diff_ops($a, $b);
  $rendered = llc_workspace_unified_diff($ops, $baseId . '/' . $rel, $toLabel, (int)($args['context_lines'] ?? 3), 120000);
  return ['ok'=>true,'path'=>$rel,'snapshot_id'=>$baseId,'compare_snapshot_id'=>$compareId,'compare_target'=>$compareId !== null ? 'snapshot' : 'current'] + $rendered;
}

function llc_workspace_mkdir_result(PDO $db, array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, true);
  $workspaceId = (string)$ctx['id'];
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  llc_workspace_assert_no_symlink_path($workspaceId, $rel, true);
  $dir = llc_workspace_path($workspaceId, $rel);
  if (is_dir($dir)) return ['ok'=>true,'path'=>$rel,'created'=>false,'existed'=>true];
  if (file_exists($dir) || is_link($dir)) throw new RuntimeException('Path already exists and is not a directory');
  if (!mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Could not create directory');
  llc_workspace_assert_no_symlink_path($workspaceId, $rel, true);
  llc_workspace_touch($db, $workspaceId);
  return ['ok'=>true,'path'=>$rel,'created'=>true,'existed'=>false];
}

function llc_workspace_rmdir_result(PDO $db, array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, true);
  $workspaceId = (string)$ctx['id'];
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  llc_workspace_assert_no_symlink_path($workspaceId, $rel, true);
  $dir = llc_workspace_path($workspaceId, $rel);
  if (is_link($dir)) throw new RuntimeException('Symbolic links are not allowed in workspaces');
  if (!file_exists($dir)) throw new RuntimeException('Directory does not exist');
  if (!is_dir($dir)) throw new RuntimeException('Path is not a directory');
  $items = @scandir($dir);
  if (!is_array($items)) throw new RuntimeException('Could not inspect directory');
  foreach ($items as $item) {
    if ($item !== '.' && $item !== '..') throw new RuntimeException('Directory is not empty');
  }
  if (!@rmdir($dir)) throw new RuntimeException('Could not remove directory');
  llc_workspace_touch($db, $workspaceId);
  return ['ok'=>true,'path'=>$rel,'removed'=>true];
}

function llc_workspace_prune_snapshots(string $workspaceId, int $keep = 100): void {
  $dir = llc_workspace_snapshots_dir($workspaceId);
  $items = @scandir($dir);
  if (!is_array($items)) return;
  $snaps = [];
  foreach ($items as $item) {
    if (str_starts_with($item, 'snap_') && is_dir($dir . '/' . $item) && !is_link($dir . '/' . $item)) $snaps[] = $item;
  }
  rsort($snaps, SORT_STRING);
  foreach (array_slice($snaps, max(1, $keep)) as $old) llc_workspace_remove_tree($dir . '/' . $old);
}

function llc_workspace_snapshot_file(array $ctx, string $rel): ?string {
  $workspaceId = (string)$ctx['id'];
  $file = llc_workspace_path($workspaceId, $rel);
  if (!is_file($file)) return null;
  $snapId = 'snap_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4));
  $dest = llc_workspace_snapshots_dir($workspaceId) . '/' . $snapId . '/' . $rel;
  $dir = dirname($dest);
  if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Could not create workspace snapshot');
  if (!copy($file, $dest)) throw new RuntimeException('Could not create workspace snapshot');
  llc_workspace_prune_snapshots($workspaceId, 100);
  return $snapId;
}

function llc_workspace_write_file(array $ctx, string $rel, string $content): array {
  $workspaceId = (string)$ctx['id'];
  if (strlen($content) > 5 * 1024 * 1024) throw new RuntimeException('Content exceeds the 5 MB file limit');
  llc_workspace_mkdir_parent($workspaceId, $rel);
  $file = llc_workspace_path($workspaceId, $rel);
  $tmp = $file . '.llc_tmp_' . bin2hex(random_bytes(4));
  if (file_put_contents($tmp, $content, LOCK_EX) === false) throw new RuntimeException('Could not write temporary file');
  if (!@rename($tmp, $file)) {
    if (is_file($file) && !@unlink($file)) { @unlink($tmp); throw new RuntimeException('Could not replace file'); }
    if (!@rename($tmp, $file)) { @unlink($tmp); throw new RuntimeException('Could not finalize file write'); }
  }
  return ['sha256'=>hash_file('sha256',$file),'size'=>(int)(@filesize($file) ?: 0)];
}

function llc_workspace_write_result(PDO $db, array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, true);
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  llc_workspace_assert_no_symlink_path((string)$ctx['id'], $rel, true);
  $file = llc_workspace_path((string)$ctx['id'], $rel);
  $exists = is_file($file);
  if (file_exists($file) && !$exists) throw new RuntimeException('Path is not a regular file');
  if (!$exists && array_key_exists('create', $args) && empty($args['create'])) throw new RuntimeException('File does not exist and create=false');
  $expected = trim((string)($args['expected_sha256'] ?? ''));
  if ($exists && $expected === '') throw new RuntimeException('Read the existing file first and supply expected_sha256 before overwriting it');
  if ($expected !== '') {
    if (!$exists) throw new RuntimeException('expected_sha256 was supplied but the file does not exist');
    $actual = hash_file('sha256',$file);
    if (!hash_equals(strtolower($expected), strtolower($actual))) throw new RuntimeException('File changed since it was read (SHA-256 mismatch)');
  }
  $snapshotId = $exists ? llc_workspace_snapshot_file($ctx, $rel) : null;
  $meta = llc_workspace_write_file($ctx, $rel, (string)($args['content'] ?? ''));
  llc_workspace_touch($db, (string)$ctx['id']);
  return ['ok'=>true,'path'=>$rel,'created'=>!$exists,'snapshot_id'=>$snapshotId] + $meta;
}

function llc_workspace_replace_result(PDO $db, array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, true);
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  llc_workspace_assert_no_symlink_path((string)$ctx['id'], $rel, true);
  $file = llc_workspace_path((string)$ctx['id'], $rel);
  if (!is_file($file)) throw new RuntimeException('File not found: ' . $rel);
  if (llc_workspace_is_binary($file)) throw new RuntimeException('Binary files cannot be edited as text');
  $size = (int)(@filesize($file) ?: 0);
  if ($size > 5 * 1024 * 1024) throw new RuntimeException('File is too large to edit (5 MB max)');
  $expectedHash = trim((string)($args['expected_sha256'] ?? ''));
  $actualHash = hash_file('sha256',$file);
  if ($expectedHash === '') throw new RuntimeException('Read the file first and supply expected_sha256 before editing it');
  if (!hash_equals(strtolower($expectedHash), strtolower($actualHash))) throw new RuntimeException('File changed since it was read (SHA-256 mismatch)');
  $search = (string)($args['search'] ?? '');
  if ($search === '') throw new RuntimeException('workspace_replace: missing search');
  $replacement = (string)($args['replacement'] ?? '');
  $regex = !empty($args['regex']);
  $expectedCount = (int)($args['expected_replacements'] ?? 0);
  if ($expectedCount < 1 || $expectedCount > 10000) throw new RuntimeException('expected_replacements must be between 1 and 10000');
  $content = file_get_contents($file);
  if (!is_string($content)) throw new RuntimeException('Could not read file');
  $count = 0;
  if ($regex) {
    $pattern = '~' . str_replace('~', '\\~', $search) . '~u';
    if (@preg_match($pattern, '') === false) throw new RuntimeException('Invalid regular expression');
    $next = preg_replace($pattern, $replacement, $content, -1, $count);
    if (!is_string($next)) throw new RuntimeException('Regular expression replacement failed');
  } else {
    $next = str_replace($search, $replacement, $content, $count);
  }
  if ($count !== $expectedCount) throw new RuntimeException('Replacement count mismatch: expected ' . $expectedCount . ', found ' . $count);
  if (!empty($args['dry_run'])) return ['ok'=>true,'path'=>$rel,'dry_run'=>true,'replacements'=>$count,'sha256'=>$actualHash];
  $snapshotId = llc_workspace_snapshot_file($ctx, $rel);
  $meta = llc_workspace_write_file($ctx, $rel, $next);
  llc_workspace_touch($db, (string)$ctx['id']);
  return ['ok'=>true,'path'=>$rel,'replacements'=>$count,'snapshot_id'=>$snapshotId] + $meta;
}

function llc_workspace_delete_result(PDO $db, array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, true);
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  llc_workspace_assert_no_symlink_path((string)$ctx['id'], $rel, true);
  $file = llc_workspace_path((string)$ctx['id'], $rel);
  if (!is_file($file)) throw new RuntimeException('Only regular files can be deleted in this version');
  $expected = trim((string)($args['expected_sha256'] ?? ''));
  $actual = hash_file('sha256',$file);
  if ($expected === '') throw new RuntimeException('Read the file first and supply expected_sha256 before deleting it');
  if (!hash_equals(strtolower($expected), strtolower($actual))) throw new RuntimeException('File changed since it was read (SHA-256 mismatch)');
  $snapshotId = llc_workspace_snapshot_file($ctx, $rel);
  if (!@unlink($file)) throw new RuntimeException('Could not delete file');
  llc_workspace_touch($db, (string)$ctx['id']);
  return ['ok'=>true,'path'=>$rel,'deleted'=>true,'snapshot_id'=>$snapshotId];
}

function llc_workspace_restore_result(PDO $db, array $ctx, array $args): array {
  $ctx = llc_workspace_require_context($ctx, true);
  $rel = llc_workspace_normalize_rel((string)($args['path'] ?? ''));
  $snapId = llc_workspace_validate_snapshot_id((string)($args['snapshot_id'] ?? ''));
  $source = llc_workspace_snapshot_file_path((string)$ctx['id'], $snapId, $rel);
  if (!is_file($source) || is_link($source)) throw new RuntimeException('Snapshot file not found');
  $currentSnapshot = is_file(llc_workspace_path((string)$ctx['id'], $rel)) ? llc_workspace_snapshot_file($ctx, $rel) : null;
  $content = file_get_contents($source);
  if (!is_string($content)) throw new RuntimeException('Could not read snapshot');
  $meta = llc_workspace_write_file($ctx, $rel, $content);
  llc_workspace_touch($db, (string)$ctx['id']);
  return ['ok'=>true,'path'=>$rel,'restored_from'=>$snapId,'previous_snapshot_id'=>$currentSnapshot] + $meta;
}
