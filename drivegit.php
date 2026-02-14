<?php
/**
 * Drive PHP Pro - File Explorer
 * * HINWEIS FÜR GROSSE DATEIEN:
 * Falls Uploads oder das Speichern fehlschlagen, müssen folgende Werte in der php.ini angepasst werden:
 * upload_max_filesize = 100M
 * post_max_size = 105M
 * memory_limit = 256M
 */

// Session starten für Token-Management (Download-Links)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --- KONFIGURATION ---
// Standard: Root-Pfad ohne Zusatz
$rootPath = $_SERVER['DOCUMENT_ROOT'];
$sharesFile = "shares.json"; // Speicherort für Freigaben

// OnlyOffice Konfiguration
// URL zu Ihrem OnlyOffice Document Server (ohne Slash am Ende)
// Beispiel: https://documentserver.example.com
$onlyOfficeUrl = ""; 

// WICHTIG: Das Secret aus Ihrer OnlyOffice Config (local.json oder docker environment JWT_SECRET)
// Wenn dieser Wert falsch ist, erscheint der Fehler "Sicherheitstoken ist nicht korrekt"
$onlyOfficeSecret = ""; 

// --- TEMPLATES FÜR NEUE DATEIEN (Base64 encoded empty valid files) ---
// Dies verhindert "Datei ist beschädigt" Fehler beim Öffnen
$emptyDocxBase64 = "";

$emptyXlsxBase64 = "";


// Konfigurationsordner erstellen, falls nicht vorhanden
if (!is_dir(dirname($sharesFile))) {
    @mkdir(dirname($sharesFile), 0777, true);
}

// Prüfen, ob 'path' per GET übergeben wurde (z.B. ?path=/)
if (isset($_GET['path'])) {
    $path = $_GET['path'];
    // Sicherheitsbereinigung um Directory Traversal zu erschweren
    $path = str_replace('..', '', $path);
    // Den Pfad an DOCUMENT_ROOT anhängen
    $rootPath = $_SERVER['DOCUMENT_ROOT'] . $path;
}

// --- FREIGABE-LOGIK (NEU) ---
$isPublicAccess = isset($_REQUEST['share_access']) && $_REQUEST['share_access'] == 'true';
$shareId = $_REQUEST['share_id'] ?? null;

// Standard-Berechtigungen (Admin darf alles)
$canUpload = true;
$canDelete = true;
$canMove = true; // Beinhaltet auch Umbenennen

if ($shareId) {
    $shares = file_exists($sharesFile) ? json_decode(file_get_contents($sharesFile), true) : [];
    
    if (isset($shares[$shareId])) {
        $config = $shares[$shareId];
        
        // 1. Ablaufdatum prüfen
        if (!empty($config['expires']) && strtotime($config['expires']) < time()) {
            if (isset($_REQUEST['action'])) { header('Content-Type: application/json'); echo json_encode(['error' => 'Link abgelaufen']); exit; }
            die_error_page("Dieser Freigabe-Link ist abgelaufen.");
        }
        
        // 2. Passwort prüfen
        if (!empty($config['password'])) {
            // Wenn Passwort gesendet wurde, in Session speichern
            if (isset($_POST['share_password']) && $_POST['share_password'] === $config['password']) {
                $_SESSION['share_auth_' . $shareId] = true;
            }
            
            // Wenn nicht authentifiziert, Formular anzeigen
            if (!isset($_SESSION['share_auth_' . $shareId])) {
                // Bei API Anfragen JSON Fehler senden, sonst HTML Formular
                if (isset($_REQUEST['action'])) { 
                    header('Content-Type: application/json'); 
                    echo json_encode(['error' => 'Zugriff verweigert (Passwort)']); 
                    exit; 
                }
                include_password_prompt($shareId);
                exit;
            }
        }
        
        // Zugriff gewähren: Root-Pfad auf den freigegebenen Ordner setzen
        $rootPath = $_SERVER['DOCUMENT_ROOT'] . $config['path'];
        $isPublicAccess = true;
        
        // Berechtigungen aus Konfiguration laden (Standard: false für Gäste)
        $perms = $config['permissions'] ?? [];
        $canUpload = !empty($perms['upload']);
        $canDelete = !empty($perms['delete']);
        $canMove = !empty($perms['move']);
        
    } else {
        if (isset($_REQUEST['action'])) { header('Content-Type: application/json'); echo json_encode(['error' => 'Ungültiger Freigabe-Link']); exit; }
        die_error_page("Ungültiger Freigabe-Link.");
    }
}

$isDownloadAction = isset($_REQUEST['action']) && $_REQUEST['action'] === 'download';
$isOnlyOfficeSave = isset($_REQUEST['action']) && $_REQUEST['action'] === 'onlyoffice_save';

// Login Check einbinden (nur wenn kein Download, kein Callback und kein öffentlicher Share-Link)
if (!$isDownloadAction && !$isOnlyOfficeSave && !$isPublicAccess && file_exists($_SERVER['DOCUMENT_ROOT'] . "/conf/login_check.php")) {
    include($_SERVER['DOCUMENT_ROOT'] . "/conf/login_check.php");
}

// --- API HANDLER ---
if (isset($_REQUEST['action'])) {
    $action = $_REQUEST['action'];
    
    $baseReal = realpath($rootPath);
    // Bei Public Access ist baseReal der freigegebene Ordner, sonst Document Root
    if (!$isPublicAccess) {
        if (!$baseReal) $baseReal = realpath($_SERVER['DOCUMENT_ROOT']);
    }

    // Hilfsfunktion: Pfad Validierung (Security)
    function getSafePath($path, $base) {
        if (!$path) return false;
        $real = realpath($path);
        
        if ($real === false) {
             $dir = dirname($path);
             $realDir = realpath($dir);
             if ($realDir !== false && strpos($realDir, $base) === 0) {
                 return $path; 
             }
             return false;
        }

        if (strpos($real, $base) !== 0) return false;
        return $real;
    }

    // Hilfsfunktion: Letzten Fehler formatieren
    function getLastErrorMsg($default = 'Unbekannter Fehler') {
        $err = error_get_last();
        if ($err && isset($err['message'])) {
            return $err['message'];
        }
        return $default;
    }

    // Hilfsfunktion: Rekursives Kopieren für Ordner
    function recursiveCopy($src, $dst) {
        if (is_dir($src)) {
            if (!is_dir($dst)) {
                if (!mkdir($dst, 0777, true)) return false;
            }
            $dir = opendir($src);
            while(false !== ( $file = readdir($dir)) ) {
                if (( $file != '.' ) && ( $file != '..' )) {
                    if (!recursiveCopy($src . DIRECTORY_SEPARATOR . $file, $dst . DIRECTORY_SEPARATOR . $file)) {
                        return false;
                    }
                }
            }
            closedir($dir);
            return true;
        } else {
            return copy($src, $dst);
        }
    }

    // Hilfsfunktion: Eindeutigen Dateinamen generieren (z.B. datei (1).txt)
    function getUniquePath($path) {
        if (!file_exists($path)) return $path;
        
        $info = pathinfo($path);
        $dir = $info['dirname'];
        $filename = $info['filename'];
        $ext = isset($info['extension']) ? '.' . $info['extension'] : '';
        
        $i = 1;
        while (file_exists($dir . DIRECTORY_SEPARATOR . $filename . " ($i)" . $ext)) {
            $i++;
        }
        return $dir . DIRECTORY_SEPARATOR . $filename . " ($i)" . $ext;
    }

    // Hilfsfunktion: Datei-Typ für OnlyOffice ermitteln
    function getOnlyOfficeDocType($ext) {
        $ext = strtolower($ext);
        if (in_array($ext, ['doc', 'docx', 'txt', 'odt', 'rtf', 'pdf'])) return 'word';
        if (in_array($ext, ['xls', 'xlsx', 'csv', 'ods'])) return 'cell';
        if (in_array($ext, ['ppt', 'pptx', 'odp'])) return 'slide';
        return 'word'; // Fallback
    }

    // Hilfsfunktion: JWT Token generieren (HS256)
    function jwt_encode($payload, $key) {
        $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);
        
        // Base64Url Encode Helper
        $b64Url = function($data) {
            return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($data));
        };

        $base64UrlHeader = $b64Url($header);
        $base64UrlPayload = $b64Url(json_encode($payload));
        $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, $key, true);
        $base64UrlSignature = $b64Url($signature);

        return $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;
    }

    try {
        switch ($action) {
            // --- NEW FILE CREATION (Word/Excel) ---
            case 'create_file':
                if ($isPublicAccess && !$canUpload) throw new Exception("Erstellen nicht erlaubt.");
                header('Content-Type: application/json');
                
                $path = $_POST['path'] ?? '';
                $name = $_POST['name'] ?? '';
                $type = $_POST['type'] ?? '';
                
                $targetDir = getSafePath($path, $baseReal);
                if (!$targetDir || !is_dir($targetDir)) throw new Exception('Zielverzeichnis ungültig');
                
                // Add extension if missing
                if ($type === 'docx' && substr($name, -5) !== '.docx') $name .= '.docx';
                if ($type === 'xlsx' && substr($name, -5) !== '.xlsx') $name .= '.xlsx';
                
                $targetFile = $targetDir . DIRECTORY_SEPARATOR . $name;
                
                // Nutze getUniquePath um Überschreiben zu verhindern
                $targetFile = getUniquePath($targetFile);
                
                // Create file from template
                $content = "";
                if ($type === 'docx') {
                    global $emptyDocxBase64;
                    $content = base64_decode($emptyDocxBase64);
                } elseif ($type === 'xlsx') {
                    global $emptyXlsxBase64;
                    $content = base64_decode($emptyXlsxBase64);
                } else {
                    throw new Exception("Ungültiger Dateityp.");
                }
                
                if (file_put_contents($targetFile, $content) === false) throw new Exception("Konnte Datei nicht erstellen.");
                
                echo json_encode(['success' => true]);
                break;
            
            // --- COPY ACTION (NEW) ---
            case 'copy':
                if ($isPublicAccess && !$canUpload) throw new Exception("Kopieren nicht erlaubt.");
                header('Content-Type: application/json');
                
                $path = $_POST['path'] ?? '';
                $targetDir = $_POST['target'] ?? '';
                
                $source = getSafePath($path, $baseReal);
                $dest = getSafePath($targetDir, $baseReal);
                
                if (!$source || !$dest || !is_dir($dest)) throw new Exception('Pfade ungültig');
                
                // Generiere eindeutigen Zielpfad
                $newPath = $dest . DIRECTORY_SEPARATOR . basename($source);
                $newPath = getUniquePath($newPath);
                
                if (!recursiveCopy($source, $newPath)) {
                    throw new Exception('Kopieren fehlgeschlagen: ' . getLastErrorMsg());
                }
                echo json_encode(['success' => true]);
                break;

            // --- ONLYOFFICE EDITOR PAGE ---
            case 'onlyoffice_editor':
                $token = $_GET['token'] ?? '';
                $targetFile = null;
                if(isset($_SESSION['file_tokens'][$token])) {
                    $targetFile = $_SESSION['file_tokens'][$token];
                }

                if (!$targetFile || !file_exists($targetFile)) {
                    die_error_page("Datei nicht gefunden oder Sitzung abgelaufen.");
                }

                $fileName = basename($targetFile);
                $fileExt = pathinfo($targetFile, PATHINFO_EXTENSION);
                $docType = getOnlyOfficeDocType($fileExt);
                
                // Key für Kollaboration (Muss sich ändern, wenn Datei sich ändert, sonst Cache-Probleme)
                $docKey = md5($targetFile . filemtime($targetFile));
                
                // URLs konstruieren
                $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
                $baseUrl = $protocol . "://" . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
                
                // WICHTIG: Pfad Base64 encodiert übergeben, damit Callback ohne Session funktioniert
                $encodedPath = base64_encode($targetFile);
                
                // Download URL für OnlyOffice (muss öffentlich erreichbar sein)
                $downloadUrl = $baseUrl . "?action=download&encoded=" . urlencode($encodedPath);
                
                // Callback URL für das Speichern
                $callbackUrl = $baseUrl . "?action=onlyoffice_save&encoded=" . urlencode($encodedPath);
                
                // Konfiguration für OnlyOffice
                $config = [
                    "document" => [
                        "fileType" => $fileExt,
                        "key" => $docKey,
                        "title" => $fileName,
                        "url" => $downloadUrl,
                        "permissions" => [
                            "download" => true,
                            "edit" => true,
                            "print" => true
                        ]
                    ],
                    "documentType" => $docType,
                    "editorConfig" => [
                        "callbackUrl" => $callbackUrl,
                        "lang" => "de-DE",
                        "user" => [
                            "id" => session_id(),
                            "name" => "Gast" // Optional: Name aus Session
                        ],
                        "customization" => [
                            "forcesave" => true,
                        ]
                    ]
                ];

                // JWT Signierung
                if (!empty($onlyOfficeSecret)) {
                    $token = jwt_encode($config, $onlyOfficeSecret);
                    $config['token'] = $token;
                }

                ?>
                <!DOCTYPE html>
                <html style="height: 100%;">
                <head>
                    <title>Bearbeiten: <?php echo htmlspecialchars($fileName); ?></title>
                    <meta charset="utf-8">
                    <meta name="viewport" content="width=device-width, initial-scale=1.0">
                    <script type="text/javascript" src="<?php echo $onlyOfficeUrl; ?>/web-apps/apps/api/documents/api.js"></script>
                    <style>body, html { margin: 0; padding: 0; height: 100%; overflow: hidden; }</style>
                </head>
                <body>
                    <div id="placeholder"></div>
                    <script type="text/javascript">
                        var docEditor = new DocsAPI.DocEditor("placeholder", <?php echo json_encode($config); ?>);
                    </script>
                </body>
                </html>
                <?php
                exit; // HTML Ausgabe beenden
                break;

            // --- ONLYOFFICE CALLBACK (SPEICHERN) ---
            case 'onlyoffice_save':
                // Wir müssen den Pfad aus dem 'encoded' Parameter holen, da OnlyOffice keine Cookies sendet
                $targetFile = '';
                if (isset($_GET['encoded'])) {
                    $decoded = base64_decode($_GET['encoded']);
                    if ($decoded) $targetFile = getSafePath($decoded, $baseReal);
                }
                
                // Callback Body lesen
                if (($body = file_get_contents('php://input')) === false) {
                    echo json_encode(["error" => 1, "message" => "Empty body"]); exit;
                }
                
                $data = json_decode($body, true);
                
                // Status 2 = Ready for saving, 6 = Force save
                if (isset($data['status']) && ($data['status'] == 2 || $data['status'] == 6)) {
                    
                    if (!$targetFile || !file_exists($targetFile)) {
                         echo json_encode(["error" => 1, "message" => "File not found"]); exit;
                    }
                    
                    if (isset($data['url'])) {
                        $downloadUri = $data['url'];
                        
                        // Datei vom OnlyOffice Server herunterladen
                        $newData = file_get_contents($downloadUri);
                        if ($newData === false) {
                            echo json_encode(["error" => 1, "message" => "Download failed"]); exit;
                        }
                        
                        // Lokal überschreiben
                        if (file_put_contents($targetFile, $newData) === false) {
                             echo json_encode(["error" => 1, "message" => "Write failed"]); exit;
                        }
                    }
                }
                
                // Immer Success zurückgeben, damit OO nicht meckert (außer bei fatal errors)
                echo json_encode(["error" => 0]);
                exit;
                break;

            case 'scan':
                header('Content-Type: application/json');
                $reqDir = $_GET['dir'] ?? $rootPath;
                if (empty($reqDir)) $reqDir = $rootPath;
                
                $targetReal = getSafePath($reqDir, $baseReal);
                
                if (!$targetReal) throw new Exception('Zugriff verweigert (Pfad außerhalb erlaubt)');
                if (!is_readable($targetReal)) throw new Exception('Zugriff verweigert: Ordner nicht lesbar');

                $items = scandir($targetReal);
                $files = [];
                $docRoot = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']);

                if (!isset($_SESSION['file_tokens'])) {
                    $_SESSION['file_tokens'] = [];
                }

                foreach ($items as $item) {
                    if ($item === '.' || $item === '..') continue;
                    $fullPath = $targetReal . DIRECTORY_SEPARATOR . $item;
                    $fullPath = str_replace('\\', '/', $fullPath);
                    
                    $isDir = is_dir($fullPath);
                    $ext = pathinfo($fullPath, PATHINFO_EXTENSION);
                    $webPath = str_replace($docRoot, '', $fullPath);
                    
                    // Token generieren
                    $token = substr(md5($fullPath . 'salt_kerp'), 0, 12);
                    $_SESSION['file_tokens'][$token] = $fullPath;

                    $content = null;
                    if (!$isDir && filesize($fullPath) < 2000000 && in_array(strtolower($ext), ['txt', 'md', 'json', 'css', 'js', 'html', 'php', 'xml', 'log'])) {
                        $content = file_get_contents($fullPath);
                    }

                    $files[] = [
                        'name' => $item,
                        'type' => $isDir ? 'folder' : 'file',
                        'extension' => strtolower($ext),
                        'path' => $fullPath,
                        'size' => $isDir ? '--' : formatSizeUnits(filesize($fullPath)),
                        'date' => date("d.m.Y", filemtime($fullPath)),
                        'url' => $webPath,
                        'token' => $token,
                        'content' => $content
                    ];
                }
                echo json_encode($files);
                break;

            case 'create_share':
                if ($isPublicAccess) throw new Exception("Nicht erlaubt im Gast-Modus");
                
                header('Content-Type: application/json');
                $path = $_POST['path'] ?? '';
                $pass = $_POST['password'] ?? '';
                $expiry = $_POST['expiry'] ?? '';
                
                $pUpload = isset($_POST['perm_upload']) && $_POST['perm_upload'] === 'true';
                $pMove = isset($_POST['perm_move']) && $_POST['perm_move'] === 'true';
                $pDelete = isset($_POST['perm_delete']) && $_POST['perm_delete'] === 'true';
                
                $docRoot = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']);
                $targetReal = getSafePath($path, realpath($_SERVER['DOCUMENT_ROOT']));
                if (!$targetReal) throw new Exception("Ungültiger Pfad");

                $relPath = str_replace($docRoot, '', str_replace('\\', '/', $targetReal));
                $newShareId = substr(md5($relPath . time() . rand()), 0, 10);
                $shares = file_exists($sharesFile) ? json_decode(file_get_contents($sharesFile), true) : [];
                
                $shares[$newShareId] = [
                    'path' => $relPath,
                    'password' => $pass,
                    'expires' => $expiry, 
                    'created' => date('Y-m-d H:i:s'),
                    'permissions' => ['upload' => $pUpload, 'move' => $pMove, 'delete' => $pDelete]
                ];
                
                if (file_put_contents($sharesFile, json_encode($shares, JSON_PRETTY_PRINT))) {
                    echo json_encode(['success' => true, 'share_id' => $newShareId]);
                } else {
                    throw new Exception("Konnte Freigabe nicht speichern.");
                }
                break;

            case 'list_shares':
                if ($isPublicAccess) throw new Exception("Nicht erlaubt.");
                header('Content-Type: application/json');
                $shares = file_exists($sharesFile) ? json_decode(file_get_contents($sharesFile), true) : [];
                echo json_encode($shares);
                break;

            case 'delete_share':
                if ($isPublicAccess) throw new Exception("Nicht erlaubt.");
                header('Content-Type: application/json');
                $id = $_POST['id'] ?? '';
                $shares = file_exists($sharesFile) ? json_decode(file_get_contents($sharesFile), true) : [];
                if (isset($shares[$id])) {
                    unset($shares[$id]);
                    file_put_contents($sharesFile, json_encode($shares, JSON_PRETTY_PRINT));
                }
                echo json_encode(['success' => true]);
                break;

            case 'search':
                header('Content-Type: application/json');
                $reqDir = $_GET['dir'] ?? $rootPath;
                $query = $_GET['q'] ?? '';
                if (strlen($query) < 1) { echo json_encode([]); exit; }
                
                $targetReal = getSafePath($reqDir, $baseReal);
                if (!$targetReal) throw new Exception('Zugriff verweigert');
                
                $files = [];
                $docRoot = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']);
                if (!isset($_SESSION['file_tokens'])) $_SESSION['file_tokens'] = [];
                
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($targetReal, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
                foreach ($iterator as $file) {
                    if (stripos($file->getFilename(), $query) !== false) {
                        $fullPath = str_replace('\\', '/', $file->getRealPath());
                        $isDir = $file->isDir();
                        $ext = $file->getExtension();
                        $webPath = str_replace($docRoot, '', $fullPath);
                        $token = substr(md5($fullPath . 'salt_kerp'), 0, 12);
                        $_SESSION['file_tokens'][$token] = $fullPath;

                        $files[] = [
                            'name' => $file->getFilename(),
                            'type' => $isDir ? 'folder' : 'file',
                            'extension' => strtolower($ext),
                            'path' => $fullPath,
                            'size' => $isDir ? '--' : formatSizeUnits($file->getSize()),
                            'date' => date("d.m.Y", $file->getMTime()),
                            'url' => $webPath,
                            'token' => $token,
                            'content' => null
                        ];
                        if (count($files) >= 500) break;
                    }
                }
                echo json_encode($files);
                break;

            case 'download':
                $target = '';
                if (isset($_GET['encoded'])) {
                    $decoded = base64_decode($_GET['encoded']);
                    if ($decoded) $target = getSafePath($decoded, $baseReal);
                } elseif (isset($_GET['token']) && isset($_SESSION['file_tokens'][$_GET['token']])) {
                    $target = $_SESSION['file_tokens'][$_GET['token']];
                } elseif (isset($_GET['path'])) {
                    $target = getSafePath($_GET['path'], $baseReal);
                }

                if (!$target || !file_exists($target)) throw new Exception('Download-Link ungültig oder Datei nicht gefunden');
                $safeCheck = getSafePath($target, $baseReal);
                if (!$safeCheck) throw new Exception('Zugriff verweigert');

                if (is_dir($target)) {
                    if (!class_exists('ZipArchive')) throw new Exception('ZipArchive Erweiterung fehlt');
                    $zipName = basename($target) . '.zip';
                    $zipFile = tempnam(sys_get_temp_dir(), 'zip');
                    $zip = new ZipArchive();
                    if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {
                        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
                        foreach ($files as $name => $file) {
                            if (!$file->isDir()) {
                                $filePath = $file->getRealPath();
                                $relativePath = substr($filePath, strlen($target) + 1);
                                $zip->addFile($filePath, $relativePath);
                            }
                        }
                        $zip->close();
                        if (file_exists($zipFile)) {
                            header('Content-Type: application/zip');
                            header('Content-Disposition: attachment; filename="' . $zipName . '"');
                            header('Content-Length: ' . filesize($zipFile));
                            readfile($zipFile);
                            unlink($zipFile);
                            exit;
                        } else {
                            throw new Exception('ZIP konnte nicht erstellt werden.');
                        }
                    }
                } else {
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="' . basename($target) . '"');
                    header('Content-Length: ' . filesize($target));
                    readfile($target);
                    exit;
                }
                break;

            case 'delete':
                if ($isPublicAccess && !$canDelete) throw new Exception("Löschen nicht erlaubt.");
                header('Content-Type: application/json');
                $path = $_POST['path'] ?? '';
                $target = getSafePath($path, $baseReal);
                if (!$target || $target === $baseReal) throw new Exception('Ungültiger Pfad');

                if (is_dir($target)) {
                    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                    foreach ($it as $file) {
                        if ($file->isDir()) { if (!@rmdir($file->getRealPath())) throw new Exception("Fehler"); }
                        else { if (!@unlink($file->getRealPath())) throw new Exception("Fehler"); }
                    }
                    if (!@rmdir($target)) throw new Exception("Fehler");
                } else {
                    if (!@unlink($target)) throw new Exception("Fehler");
                }
                echo json_encode(['success' => true]);
                break;

            case 'rename':
                if ($isPublicAccess && !$canMove) throw new Exception("Umbenennen nicht erlaubt.");
                header('Content-Type: application/json');
                $path = $_POST['path'] ?? '';
                $newName = $_POST['name'] ?? '';
                $target = getSafePath($path, $baseReal);
                $newPath = dirname($target) . DIRECTORY_SEPARATOR . basename($newName);
                if (!$target || !rename($target, $newPath)) throw new Exception('Umbenennen fehlgeschlagen');
                echo json_encode(['success' => true]);
                break;

            case 'move':
                if ($isPublicAccess && !$canMove) throw new Exception("Verschieben nicht erlaubt.");
                header('Content-Type: application/json');
                $path = $_POST['path'] ?? '';
                $targetDir = $_POST['target'] ?? '';
                $source = getSafePath($path, $baseReal);
                $dest = getSafePath($targetDir, $baseReal);
                
                if (!$source || !$dest || !is_dir($dest)) throw new Exception('Pfade ungültig');
                
                // Eindeutigen Namen generieren, um Überschreiben zu verhindern
                $newPath = $dest . DIRECTORY_SEPARATOR . basename($source);
                $newPath = getUniquePath($newPath);
                
                if (!@rename($source, $newPath)) throw new Exception('Verschieben fehlgeschlagen');
                echo json_encode(['success' => true]);
                break;

            case 'create_folder':
                if ($isPublicAccess && !$canUpload) throw new Exception("Ordner erstellen nicht erlaubt.");
                header('Content-Type: application/json');
                $parent = $_POST['parent'] ?? $rootPath;
                $name = $_POST['name'] ?? 'Neuer Ordner';
                $targetDir = getSafePath($parent, $baseReal);
                if (!$targetDir) throw new Exception('Zielverzeichnis ungültig');
                $newPath = $targetDir . DIRECTORY_SEPARATOR . basename($name);
                if (file_exists($newPath)) throw new Exception("Ordner existiert bereits.");
                if (!@mkdir($newPath, 0777, true)) throw new Exception('Fehler');
                echo json_encode(['success' => true]);
                break;
            
            case 'zip':
                if ($isPublicAccess && !$canUpload) throw new Exception("ZIP erstellen nicht erlaubt.");
                header('Content-Type: application/json');
                if (!class_exists('ZipArchive')) throw new Exception('ZipArchive fehlt');
                $path = $_POST['path'] ?? '';
                $target = getSafePath($path, $baseReal);
                if (!$target) throw new Exception('Ziel ungültig');
                
                $zipName = $target . '.zip';
                if (file_exists($zipName)) $zipName = dirname($target) . DIRECTORY_SEPARATOR . pathinfo($target, PATHINFO_FILENAME) . '_' . time() . '.zip';
                
                $zip = new ZipArchive();
                if ($zip->open($zipName, ZipArchive::CREATE) === TRUE) {
                    if (is_dir($target)) {
                        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
                        foreach ($files as $name => $file) {
                           if (!$file->isDir()) {
                               $zip->addFile($file->getRealPath(), substr($file->getRealPath(), strlen($target) + 1));
                           }
                        }
                    } else {
                        $zip->addFile($target, basename($target));
                    }
                    $zip->close();
                    echo json_encode(['success' => true]);
                } else {
                    throw new Exception("ZIP Fehler.");
                }
                break;

            case 'unzip':
                if ($isPublicAccess && !$canUpload) throw new Exception("Entpacken nicht erlaubt.");
                header('Content-Type: application/json');
                if (!class_exists('ZipArchive')) throw new Exception('ZipArchive fehlt');
                $path = $_POST['path'] ?? '';
                $target = getSafePath($path, $baseReal);
                if (!$target || pathinfo($target, PATHINFO_EXTENSION) !== 'zip') throw new Exception('Keine gültige ZIP');
                
                $extractPath = substr($target, 0, -4); 
                if (!file_exists($extractPath)) @mkdir($extractPath, 0777, true);
                
                $zip = new ZipArchive();
                if ($zip->open($target) === TRUE) {
                    $zip->extractTo($extractPath);
                    $zip->close();
                    echo json_encode(['success' => true]);
                } else {
                     throw new Exception("Fehler bei ZIP.");
                }
                break;

            case 'save_file':
                if ($isPublicAccess && !$canUpload) throw new Exception("Speichern nicht erlaubt.");
                header('Content-Type: application/json');
                $path = $_POST['path'] ?? '';
                $content = $_POST['content'] ?? '';
                $target = getSafePath($path, $baseReal);
                if (!$target || is_dir($target)) throw new Exception('Datei ungültig');
                if (@file_put_contents($target, $content) === false) throw new Exception('Fehler beim Speichern');
                echo json_encode(['success' => true]);
                break;

            case 'upload':
                if ($isPublicAccess && !$canUpload) throw new Exception("Upload nicht erlaubt.");
                header('Content-Type: application/json');
                if (empty($_FILES) && $_SERVER['CONTENT_LENGTH'] > 0) throw new Exception('Upload zu groß');
                $targetDir = $_POST['target'] ?? $rootPath;
                $dest = getSafePath($targetDir, $baseReal);
                if (!$dest || !is_dir($dest)) throw new Exception('Ziel ungültig');
                
                if (!empty($_FILES['files'])) {
                    foreach ($_FILES['files']['name'] as $i => $name) {
                        if ($_FILES['files']['error'][$i] === UPLOAD_ERR_OK) {
                            @move_uploaded_file($_FILES['files']['tmp_name'][$i], $dest . DIRECTORY_SEPARATOR . basename($name));
                        }
                    }
                }
                echo json_encode(['success' => true]);
                break;
        }
    } catch (Exception $e) {
        if (!headers_sent()) http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

function formatSizeUnits($bytes) {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    elseif ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    elseif ($bytes >= 1024) return number_format($bytes / 1024, 2) . ' KB';
    return $bytes . ' B';
}

function die_error_page($msg) {
    ?>
    <!DOCTYPE html><html><head><meta charset="UTF-8"><script src="https://cdn.tailwindcss.com"></script></head>
    <body class="bg-slate-50 h-screen flex items-center justify-center p-4">
        <div class="bg-white p-8 rounded-2xl shadow-xl text-center max-w-sm">
            <div class="text-red-500 mb-4 mx-auto w-12 h-12 flex items-center justify-center bg-red-100 rounded-full font-bold">!</div>
            <h2 class="text-xl font-bold mb-2">Zugriff verweigert</h2>
            <p class="text-slate-500"><?php echo htmlspecialchars($msg); ?></p>
        </div></body></html>
    <?php
    exit;
}

function include_password_prompt($id) {
    ?>
    <!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><script src="https://cdn.tailwindcss.com"></script><title>Passwort erforderlich</title></head>
    <body class="bg-slate-50 h-screen flex items-center justify-center p-4">
        <form method="POST" class="bg-white p-8 rounded-2xl shadow-xl w-full max-w-sm text-center">
            <div class="bg-blue-100 w-16 h-16 rounded-full flex items-center justify-center mx-auto mb-4 text-blue-600">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            </div>
            <h2 class="text-xl font-bold mb-2">Passwort geschützt</h2>
            <p class="text-slate-500 text-sm mb-6">Bitte geben Sie das Passwort ein, um auf diesen Ordner zuzugreifen.</p>
            <input type="password" name="share_password" autofocus class="w-full border p-3 rounded-xl mb-4 outline-none focus:ring-2 focus:ring-blue-500" placeholder="Passwort">
            <button type="submit" class="w-full bg-blue-600 text-white p-3 rounded-xl font-bold hover:bg-blue-700 transition-colors">Ordner öffnen</button>
        </form>
    </body></html>
    <?php
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Drive - KERP</title>
    <!-- Dependencies -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://code.jquery.com/ui/1.13.2/jquery-ui.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jqueryui-touch-punch/0.2.3/jquery.ui.touch-punch.min.js"></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        .scrollbar-hide::-webkit-scrollbar { display: none; }
        .ui-draggable-dragging {
            z-index: 1000 !important; opacity: 0.9; transform: scale(1.02);
            pointer-events: none; background: white !important;
            border: 1px solid #e2e8f0 !important; box-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.1);
            border-radius: 0.75rem; max-width: 250px;
        }
        .drop-hover { background-color: #eff6ff !important; border-color: #3b82f6 !important; transform: scale(1.02); }
        .tree-drop-hover { background-color: #dbeafe !important; color: #1d4ed8 !important; }
        .context-menu { display: none; position: absolute; z-index: 50; }
        .modal { display: none; }
        /* Grid adjustments for density */
        .grid-cols-table { display: grid; grid-template-columns: minmax(200px, 3fr) 100px 120px 150px 50px; align-items: center; gap: 1rem; }
        .sort-header { cursor: pointer; user-select: none; display: flex; align-items: center; transition: color 0.2s; }
        .sort-header:hover { color: #475569; }
        .sort-icon { margin-left: 4px; width: 14px; height: 14px; opacity: 0; transition: opacity 0.2s; }
        .sort-header.active .sort-icon { opacity: 1; }
        
        /* FIXED: Separate animations for Toast and generic slide-in */
        @keyframes toast-slide-in { 0% { transform: translate(-50%, -100%); opacity: 0; } 100% { transform: translate(-50%, 0); opacity: 1; } }
        .animate-toast-in { animation: toast-slide-in 0.3s cubic-bezier(0.25, 0.46, 0.45, 0.94) both; }

        @keyframes slide-in-top-generic { 0% { transform: translateY(10px); opacity: 0; } 100% { transform: translateY(0); opacity: 1; } }
        .animate-slide-in { animation: slide-in-top-generic 0.3s ease-out both; }
        
        /* NEW: Safe animation for modal content without horizontal offset */
        @keyframes fade-in-up-modal { 0% { transform: translateY(10px); opacity: 0; } 100% { transform: translateY(0); opacity: 1; } }
        .animate-fade-in-up { animation: fade-in-up-modal 0.3s ease-out both; }

        #drop-zone-overlay { background-color: rgba(59, 130, 246, 0.1); border: 4px dashed #3b82f6; backdrop-filter: blur(2px); pointer-events: none; }
        .loader { border: 2px solid #f3f3f3; border-top: 2px solid #3498db; border-radius: 50%; width: 16px; height: 16px; animation: spin 1s linear infinite; display: inline-block; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        @media (max-width: 640px) { .grid-cols-table { grid-template-columns: 1fr 50px; } .hide-mobile { display: none; } }
        .sidebar-mobile { transition: transform 0.3s ease-in-out; }
        .select-none { user-select: none; }
        
        #upload-panel { transition: transform 0.3s ease-in-out; }
        .progress-bar { transition: width 0.1s linear; }

        .editor-full {
            position: fixed !important;
            inset: 0 !important;
            width: 100% !important;
            height: 100% !important;
            max-width: none !important;
            max-height: none !important;
            border-radius: 0 !important;
            z-index: 100 !important;
        }
        
        .rotate-180 { transform: rotate(180deg); }
    </style>
</head>
<body class="bg-slate-50 text-slate-900 font-sans h-screen flex flex-col overflow-hidden relative">

    <input type="file" id="file-input" multiple class="hidden">
    <!-- Overlay for drag & drop everywhere -->
    <div id="drop-zone-overlay" class="absolute inset-0 z-[60] hidden flex flex-col items-center justify-center">
        <i data-lucide="upload-cloud" class="w-24 h-24 text-blue-600 mb-4 animate-bounce"></i>
        <span class="text-2xl font-bold text-blue-700">Dateien hier ablegen</span>
    </div>

    <!-- Welcome Modal -->
    <div id="welcome-modal" class="modal fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[80] hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md p-8 relative text-center">
            <div class="mx-auto flex items-center justify-center h-16 w-16 rounded-full bg-blue-100 mb-6">
                <i data-lucide="party-popper" class="w-8 h-8 text-blue-600"></i>
            </div>
            <h2 class="text-xl font-bold text-slate-900 mb-2">Willkommen im neuen Drive</h2>
            <p class="text-slate-500 mb-8">
                Entdecke das neue Dateimanagement von KERP. Einfach, schnell und intuitiv.
            </p>
            <button id="btn-welcome-close" class="w-full px-6 py-3 bg-blue-600 text-white rounded-xl font-bold hover:bg-blue-700 transition-all shadow-lg hover:shadow-blue-500/30">
                Loslegen
            </button>
        </div>
    </div>

    <!-- Header -->
    <header class="bg-white border-b border-slate-200 px-4 py-3 flex items-center justify-between z-40 relative">
        <div class="flex items-center space-x-3">
            <button id="btn-mobile-menu" class="md:hidden p-2 -ml-2 mr-1 text-slate-600 hover:bg-slate-100 rounded-lg"><i data-lucide="menu" class="w-6 h-6"></i></button>
            <div class="bg-blue-600 p-2 rounded-lg hidden md:block"><i data-lucide="hard-drive" class="text-white w-5 h-5 md:w-6 md:h-6"></i></div>
            <h1 class="text-lg md:text-xl font-bold tracking-tight">Drive <span class="text-xs font-normal text-slate-400 ml-2 border border-slate-200 px-2 py-0.5 rounded bg-slate-50">KERP</span></h1>
        </div>
        <div class="flex-1 max-w-md mx-4">
            <div class="relative">
                <i data-lucide="search" class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 w-4 h-4"></i>
                <input type="text" id="search-input" placeholder="Suchen..." class="w-full bg-slate-100 border-none rounded-full py-2 pl-10 pr-4 text-sm focus:ring-2 focus:ring-blue-500 outline-none transition-all">
            </div>
        </div>
        <div class="flex items-center space-x-2">
            <!-- Share Button -->
            <?php if (!$isPublicAccess): ?>
            <button id="btn-share-folder" class="p-2 text-slate-500 hover:bg-blue-50 hover:text-blue-600 rounded-full transition-colors" title="Ordner freigeben">
                 <i data-lucide="share-2" class="w-5 h-5"></i>
            </button>
            <!-- Manage Shares Button -->
            <button id="btn-manage-shares" class="p-2 text-slate-500 hover:bg-blue-50 hover:text-blue-600 rounded-full transition-colors" title="Freigaben verwalten">
                 <i data-lucide="list" class="w-5 h-5"></i>
            </button>
            <?php endif; ?>
        </div>
    </header>

    <div class="flex flex-1 overflow-hidden relative">
        <!-- Mobile Sidebar Backdrop -->
        <div id="mobile-backdrop" class="fixed inset-0 bg-slate-900/50 z-20 hidden md:hidden glass"></div>
        
        <aside id="sidebar" class="sidebar-mobile w-72 bg-white border-r border-slate-200 flex flex-col absolute inset-y-0 left-0 transform -translate-x-full md:relative md:translate-x-0 z-30 h-full shadow-xl md:shadow-none">
            <div class="p-4 border-b border-slate-100 flex justify-between items-center"><h2 class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Navigation</h2><button id="btn-close-sidebar" class="md:hidden text-slate-400 hover:text-slate-600"><i data-lucide="x" class="w-5 h-5"></i></button></div>
            <div id="sidebar-tree" class="flex-1 overflow-y-auto p-2 space-y-0.5 scrollbar-hide select-none"></div>
        </aside>

        <main class="flex-1 flex flex-col bg-slate-50 overflow-hidden relative w-full" id="main-drop-target">
            <div id="loading-overlay" class="absolute inset-0 bg-white/50 backdrop-blur-sm z-40 hidden flex items-center justify-center">
                <div class="flex flex-col items-center"><div class="loader w-10 h-10 border-4 border-blue-200 border-t-blue-600 rounded-full animate-spin mb-3"></div><span class="text-sm font-medium text-slate-500" id="loading-text">Verarbeite...</span></div>
            </div>
            <div id="notification-toast" class="absolute top-6 left-1/2 -translate-x-1/2 px-4 py-2.5 rounded-xl shadow-lg shadow-slate-200 text-sm font-semibold hidden z-50 flex items-center gap-2 border border-transparent transition-all">
                <i id="toast-icon" data-lucide="check-circle" class="w-4 h-4"></i><span id="toast-message">Nachricht</span>
            </div>

            <!-- Upload Panel -->
            <div id="upload-panel" class="absolute bottom-6 right-6 w-80 bg-white rounded-xl shadow-2xl border border-slate-200 z-50 hidden flex flex-col overflow-hidden">
                <div class="bg-slate-900 text-white px-4 py-3 flex justify-between items-center">
                    <span class="text-sm font-bold flex items-center"><i data-lucide="upload-cloud" class="w-4 h-4 mr-2"></i> Uploads</span>
                    <button id="btn-close-upload" class="hover:bg-slate-700 p-1 rounded"><i data-lucide="x" class="w-4 h-4"></i></button>
                </div>
                <div id="upload-list" class="p-0 max-h-60 overflow-y-auto"></div>
            </div>
            
            <div class="px-4 md:px-8 py-3 flex items-center justify-between bg-white border-b border-slate-100">
                <nav id="breadcrumb" class="flex items-center space-x-1 md:space-x-2 text-xs md:text-sm font-medium text-slate-500 overflow-x-auto whitespace-nowrap scrollbar-hide"></nav>
                <div class="flex items-center bg-slate-100 p-1 rounded-xl space-x-1 shrink-0 ml-2">
                    <!-- Paste Button (Hidden by default) -->
                    <button id="btn-paste" class="flex items-center space-x-2 px-3 py-1.5 bg-indigo-600 text-white rounded-lg text-xs font-semibold hover:bg-indigo-700 transition-colors shadow-sm hidden mr-2">
                        <i data-lucide="clipboard" class="w-4 h-4"></i><span class="hidden sm:inline">Einfügen</span>
                    </button>
                    
                    <?php if (!$isPublicAccess || $canUpload): ?>
                    <button id="btn-upload" class="flex items-center space-x-2 px-3 py-1.5 bg-blue-600 text-white rounded-lg text-xs font-semibold hover:bg-blue-700 transition-colors shadow-sm"><i data-lucide="upload" class="w-4 h-4"></i><span class="hidden sm:inline">Upload</span></button>
                    <!-- NEW: Office File Buttons -->
                    <div class="w-px h-4 bg-slate-300 mx-1"></div>
                    <button id="btn-new-word" class="p-1.5 text-blue-600 hover:bg-blue-50 rounded-lg" title="Neues Word-Dokument"><i data-lucide="file-text" class="w-4 h-4"></i></button>
                    <button id="btn-new-excel" class="p-1.5 text-green-600 hover:bg-green-50 rounded-lg" title="Neue Excel-Tabelle"><i data-lucide="sheet" class="w-4 h-4"></i></button>
                    <div class="w-px h-4 bg-slate-300 mx-1"></div>
                    <?php endif; ?>
                    <button id="view-grid" class="p-1.5 rounded-lg transition-all bg-white shadow-sm text-blue-600" title="Kachelansicht"><i data-lucide="layout-grid" class="w-4 h-4"></i></button>
                    <button id="view-list" class="p-1.5 rounded-lg transition-all text-slate-400 hover:text-slate-600" title="Listenansicht"><i data-lucide="list" class="w-4 h-4"></i></button>
                    <?php if (!$isPublicAccess || $canUpload): ?>
                    <div class="w-px h-4 bg-slate-300 mx-1"></div>
                    <button id="btn-new-folder" class="p-1.5 text-blue-600 hover:bg-blue-50 rounded-lg" title="Neuer Ordner"><i data-lucide="folder-plus" class="w-4 h-4"></i></button>
                    <?php endif; ?>
                </div>
            </div>

            <div id="list-header" class="hidden px-8 py-3 border-b border-slate-200 bg-white text-[11px] font-bold text-slate-400 uppercase tracking-wider grid-cols-table select-none">
                <div class="sort-header active" data-sort="name">Name <i data-lucide="chevron-up" class="sort-icon inline-block"></i></div>
                <div class="sort-header hide-mobile" data-sort="size">Größe <i data-lucide="chevron-up" class="sort-icon inline-block"></i></div>
                <div class="sort-header hide-mobile" data-sort="type">Typ <i data-lucide="chevron-up" class="sort-icon inline-block"></i></div>
                <div class="sort-header hide-mobile" data-sort="date">Geändert am <i data-lucide="chevron-up" class="sort-icon inline-block"></i></div>
                <div class="text-right pr-2"><i data-lucide="settings-2" class="w-3 h-3 inline"></i></div>
            </div>
            <div id="file-container" class="flex-1 overflow-y-auto px-4 md:px-8 py-4 scrollbar-hide pb-20"></div>
        </main>
    </div>

    <!-- Menus & Modals -->
    <div id="action-menu" class="context-menu bg-white shadow-xl border border-slate-200 rounded-xl py-2 w-48 overflow-hidden">
        <!-- OnlyOffice Button -->
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center hidden" data-action="open-onlyoffice" id="btn-open-onlyoffice">
            <i data-lucide="edit-3" class="w-4 h-4 mr-3 text-slate-400"></i> In OnlyOffice bearbeiten
        </button>
        
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center" data-action="download"><i data-lucide="download" class="w-4 h-4 mr-3 text-slate-400"></i> Herunterladen</button>
        
        <?php if (!$isPublicAccess): ?>
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center" data-action="copy-link"><i data-lucide="link" class="w-4 h-4 mr-3 text-slate-400"></i> Link kopieren</button>
        <?php endif; ?>
        
        <?php if (!$isPublicAccess || $canUpload): ?>
        <!-- NEW ZIP ACTIONS -->
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center" data-action="zip"><i data-lucide="archive" class="w-4 h-4 mr-3 text-slate-400"></i> In ZIP packen</button>
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center hidden" data-action="unzip" id="btn-unzip"><i data-lucide="file-archive" class="w-4 h-4 mr-3 text-slate-400"></i> Entpacken</button>
        
        <!-- NEW COPY/CUT ACTIONS -->
        <div class="border-t border-slate-100 my-1"></div>
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center" data-action="copy"><i data-lucide="copy" class="w-4 h-4 mr-3 text-slate-400"></i> Kopieren</button>
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center" data-action="cut"><i data-lucide="scissors" class="w-4 h-4 mr-3 text-slate-400"></i> Ausschneiden</button>
        <?php endif; ?>
        
        <?php if (!$isPublicAccess || $canMove): ?>
        <div class="border-t border-slate-100 my-1"></div>
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 flex items-center" data-action="rename"><i data-lucide="type" class="w-4 h-4 mr-3 text-slate-400"></i> Umbenennen</button>
        <?php endif; ?>
        
        <?php if (!$isPublicAccess || $canDelete): ?>
        <div class="border-t border-slate-100 my-1"></div>
        <button class="menu-action w-full text-left px-4 py-2 text-sm text-red-600 hover:bg-red-50 flex items-center" data-action="delete"><i data-lucide="trash-2" class="w-4 h-4 mr-3 text-red-400"></i> Löschen</button>
        <?php endif; ?>
    </div>

    <!-- MANAGE SHARES MODAL (NEW) -->
    <div id="manage-shares-modal" class="modal fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[95] hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl p-6 relative max-h-[80vh] flex flex-col">
            <button class="modal-close-manage absolute top-4 right-4 text-slate-400 hover:text-slate-600"><i data-lucide="x" class="w-5 h-5"></i></button>
            <div class="flex items-center justify-between mb-6">
                <div class="flex items-center space-x-3">
                    <div class="bg-blue-100 p-2 rounded-lg text-blue-600"><i data-lucide="list" class="w-6 h-6"></i></div>
                    <h3 class="text-xl font-bold text-slate-900">Aktive Freigaben</h3>
                </div>
                <!-- Search Input -->
                <div class="relative w-48">
                    <i data-lucide="search" class="absolute left-2.5 top-2.5 w-4 h-4 text-slate-400"></i>
                    <input type="text" id="share-search-input" placeholder="Suchen..." class="w-full bg-slate-50 border border-slate-200 rounded-lg py-2 pl-9 pr-3 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
            </div>
            
            <div class="flex-1 overflow-y-auto border border-slate-100 rounded-xl">
                <table class="w-full text-sm text-left text-slate-600">
                    <thead class="text-xs text-slate-700 uppercase bg-slate-50 sticky top-0">
                        <tr>
                            <th class="px-4 py-3">Pfad</th>
                            <th class="px-4 py-3">Erstellt</th>
                            <th class="px-4 py-3">Ablauf</th>
                            <th class="px-4 py-3">Passwort</th>
                            <th class="px-4 py-3 text-right">Aktion</th>
                        </tr>
                    </thead>
                    <tbody id="shares-list-body" class="divide-y divide-slate-100">
                        <!-- Content will be loaded via JS -->
                    </tbody>
                </table>
            </div>
            <div id="no-shares-msg" class="hidden text-center py-8 text-slate-400">Keine aktiven Freigaben gefunden.</div>
        </div>
    </div>

    <!-- SHARE MODAL (NEW) -->
    <div id="share-modal" class="modal fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[90] hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md p-6 relative">
            <button class="modal-close-share absolute top-4 right-4 text-slate-400 hover:text-slate-600"><i data-lucide="x" class="w-5 h-5"></i></button>
            <div class="flex items-center space-x-3 mb-6">
                <div class="bg-blue-100 p-2 rounded-lg text-blue-600"><i data-lucide="share-2" class="w-6 h-6"></i></div>
                <h3 class="text-xl font-bold text-slate-900">Ordner freigeben</h3>
            </div>
            
            <div class="space-y-4">
                <div>
                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Passwort (Optional)</label>
                    <div class="relative">
                        <i data-lucide="lock" class="absolute left-3 top-2.5 w-4 h-4 text-slate-400"></i>
                        <input type="text" id="share-pass" class="w-full border border-slate-200 bg-slate-50 p-2.5 pl-10 rounded-xl outline-none focus:ring-2 focus:ring-blue-500 transition-all" placeholder="Schutz durch Passwort">
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Ablaufdatum (Optional)</label>
                    <div class="relative">
                        <i data-lucide="calendar" class="absolute left-3 top-2.5 w-4 h-4 text-slate-400"></i>
                        <input type="date" id="share-expiry" class="w-full border border-slate-200 bg-slate-50 p-2.5 pl-10 rounded-xl outline-none focus:ring-2 focus:ring-blue-500 transition-all">
                    </div>
                </div>
                
                <div class="pt-2">
                    <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Berechtigungen für Gäste</label>
                    <div class="space-y-2">
                        <label class="flex items-center space-x-3 cursor-pointer">
                            <input type="checkbox" id="perm-upload" class="form-checkbox h-4 w-4 text-blue-600 rounded border-slate-300 focus:ring-blue-500">
                            <span class="text-sm text-slate-700">Dateien hochladen & Ordner erstellen</span>
                        </label>
                        <label class="flex items-center space-x-3 cursor-pointer">
                            <input type="checkbox" id="perm-move" class="form-checkbox h-4 w-4 text-blue-600 rounded border-slate-300 focus:ring-blue-500">
                            <span class="text-sm text-slate-700">Verschieben & Umbenennen</span>
                        </label>
                        <label class="flex items-center space-x-3 cursor-pointer">
                            <input type="checkbox" id="perm-delete" class="form-checkbox h-4 w-4 text-blue-600 rounded border-slate-300 focus:ring-blue-500">
                            <span class="text-sm text-slate-700">Löschen</span>
                        </label>
                    </div>
                </div>
                
                <!-- FIXED: Used animate-fade-in-up instead of animate-slide-in to prevent horizontal shift -->
                <div id="share-result-box" class="hidden mt-4 pt-4 border-t border-slate-100 animate-fade-in-up">
                    <label class="block text-xs font-bold text-green-600 uppercase mb-1">Ihr Freigabe-Link</label>
                    <div class="flex gap-2">
                        <input type="text" id="share-url-result" readonly class="flex-1 bg-green-50 border border-green-200 text-green-800 p-2.5 rounded-xl text-xs font-mono">
                        <button id="btn-copy-share" class="bg-green-100 text-green-700 p-2.5 rounded-xl hover:bg-green-200 transition-colors"><i data-lucide="copy" class="w-5 h-5"></i></button>
                    </div>
                </div>

                <button id="btn-generate-share" class="w-full bg-blue-600 text-white p-3 rounded-xl font-bold hover:bg-blue-700 transition-colors shadow-lg shadow-blue-500/20 mt-4 flex justify-center items-center">Link generieren <i data-lucide="arrow-right" class="w-4 h-4 ml-2"></i></button>
            </div>
        </div>
    </div>

    <!-- Rename/New Modal -->
    <div id="modal-container" class="modal fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-sm p-6 relative">
             <button id="modal-close-x" class="absolute top-4 right-4 text-slate-400 hover:text-slate-600"><i data-lucide="x" class="w-5 h-5"></i></button>
            <h3 id="modal-title" class="text-lg font-bold mb-4">Element bearbeiten</h3>
            <input type="text" id="modal-input" class="w-full border border-slate-200 rounded-xl px-4 py-3 focus:ring-2 focus:ring-blue-500 outline-none mb-6" autocomplete="off">
            <div class="flex space-x-3">
                <button id="modal-cancel" class="flex-1 px-4 py-2 bg-slate-100 text-slate-600 rounded-xl font-medium hover:bg-slate-200 transition-colors">Abbrechen</button>
                <button id="modal-confirm" class="flex-1 px-4 py-2 bg-blue-600 text-white rounded-xl font-medium hover:bg-blue-700 transition-colors">Speichern</button>
            </div>
        </div>
    </div>

    <!-- Delete Confirmation Modal -->
    <div id="delete-modal" class="modal fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[55] hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg p-6 relative text-center">
            <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-red-100 mb-4">
                <i data-lucide="trash-2" class="w-6 h-6 text-red-600"></i>
            </div>
            <h3 class="text-lg font-bold text-slate-900 mb-2">Element löschen?</h3>
            <p class="text-sm text-slate-500 mb-6 break-all" id="delete-modal-text">Sind Sie sicher, dass Sie dieses Element löschen möchten?</p>
            <div class="flex space-x-3">
                <button id="delete-cancel" class="flex-1 px-4 py-2 bg-slate-100 text-slate-700 rounded-xl font-medium hover:bg-slate-200 transition-colors">Abbrechen</button>
                <button id="delete-confirm" class="flex-1 px-4 py-2 bg-red-600 text-white rounded-xl font-medium hover:bg-red-700 transition-colors">Löschen</button>
            </div>
        </div>
    </div>
    
    <!-- Move Confirmation Modal -->
    <div id="move-modal" class="modal fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[55] hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md p-6 relative text-center">
            <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-blue-100 mb-4">
                <i data-lucide="folder-input" class="w-6 h-6 text-blue-600"></i>
            </div>
            <h3 class="text-lg font-bold text-slate-900 mb-2">Element verschieben?</h3>
            <p class="text-sm text-slate-500 mb-6" id="move-modal-text">Möchten Sie dieses Element wirklich verschieben?</p>
            <div class="flex space-x-3">
                <button id="move-cancel" class="flex-1 px-4 py-2 bg-slate-100 text-slate-700 rounded-xl font-medium hover:bg-slate-200 transition-colors">Abbrechen</button>
                <button id="move-confirm" class="flex-1 px-4 py-2 bg-blue-600 text-white rounded-xl font-medium hover:bg-blue-700 transition-colors">Verschieben</button>
            </div>
        </div>
    </div>

    <!-- Image/PDF Preview Modal -->
    <div id="image-preview-modal" class="modal fixed inset-0 bg-black/95 z-[60] hidden flex items-center justify-center p-4 backdrop-blur-sm">
        <div class="relative w-full h-full flex flex-col items-center justify-center">
            <div class="absolute top-2 right-2 md:top-6 md:right-6 z-10 flex items-center space-x-4">
                <button id="btn-close-preview" class="bg-white/10 hover:bg-white/20 text-white p-2 rounded-full transition-colors backdrop-blur-md">
                    <i data-lucide="x" class="w-6 h-6"></i>
                </button>
            </div>
            <!-- Image Content -->
            <div id="preview-content-img" class="flex-1 w-full h-full flex items-center justify-center p-2 md:p-8 hidden">
                <img id="preview-image" src="" alt="Preview" class="max-w-full max-h-full object-contain rounded shadow-2xl select-none" draggable="false">
            </div>
            <!-- PDF Content -->
            <div id="preview-content-pdf" class="flex-1 w-full h-full p-2 md:p-8 hidden">
                <iframe id="preview-pdf-frame" src="" class="w-full h-full rounded shadow-2xl bg-white"></iframe>
            </div>
        </div>
    </div>

    <!-- Text Editor -->
    <div id="text-editor-modal" class="modal fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[70] hidden flex items-center justify-center p-2 md:p-6">
        <div id="editor-dialog" class="bg-white rounded-xl shadow-2xl w-full max-w-4xl h-[85vh] flex flex-col overflow-hidden border border-slate-200 transition-all duration-300">
            <div class="px-6 py-3 border-b border-slate-200 flex justify-between items-center bg-slate-50">
                <div class="flex items-center space-x-3"><div class="bg-blue-100 p-2 rounded-lg text-blue-600"><i data-lucide="file-edit" class="w-5 h-5"></i></div><div><h3 id="editor-filename" class="font-bold text-slate-700 text-sm">filename.txt</h3><p class="text-xs text-slate-400">Bearbeitungsmodus</p></div></div>
                <div class="flex items-center space-x-1">
                    <button id="btn-editor-expand" class="text-slate-400 hover:text-slate-600 transition-colors p-2 hover:bg-slate-200 rounded-lg" title="Vollbild umschalten">
                        <i id="expand-icon" data-lucide="maximize-2" class="w-5 h-5"></i>
                    </button>
                    <button id="btn-close-editor" class="text-slate-400 hover:text-slate-600 transition-colors p-2 hover:bg-slate-200 rounded-lg" title="Schließen">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
            </div>
            <div class="flex-1 bg-white relative"><textarea id="editor-content" class="w-full h-full p-6 resize-none focus:outline-none font-mono text-sm text-slate-800 leading-relaxed overflow-y-auto" spellcheck="false"></textarea></div>
            <div class="px-6 py-4 border-t border-slate-200 bg-slate-50 flex justify-between items-center">
                <div class="text-xs text-slate-400 font-medium hidden sm:block">Drücke STRG+S zum Speichern</div>
                <div class="flex space-x-3 ml-auto">
                    <button id="btn-editor-cancel" class="px-4 py-2 text-slate-600 hover:bg-slate-200 rounded-lg text-sm font-medium transition-colors">Abbrechen</button>
                    <?php if (!$isPublicAccess || $canUpload): ?>
                    <button id="btn-editor-save" class="px-5 py-2 bg-blue-600 text-white rounded-lg text-sm font-semibold hover:bg-blue-700 shadow-sm transition-all flex items-center"><i data-lucide="save" class="w-4 h-4 mr-2"></i> Speichern</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script>
        $(document).ready(function() {
            let mockFiles = []; 
            let idCounter = 1;
            let currentFolderId = 0; 
            let rootPathStr = "<?php echo addslashes($rootPath); ?>";
            let idToPathMap = { 0: rootPathStr };
            let pathToIdMap = {};
            pathToIdMap[rootPathStr] = 0;

            // Permissions injected from PHP to JS
            const perms = {
                upload: <?php echo json_encode($canUpload); ?>,
                move: <?php echo json_encode($canMove); ?>,
                delete: <?php echo json_encode($canDelete); ?>
            };
            const onlyOfficeUrl = "<?php echo $onlyOfficeUrl; ?>"; // Server-Side Config

            let allFolders = [];
            allFolders.push({ id: 0, name: 'Root', parent: null, path: rootPathStr, hasChildren: true, loaded: false });

            let activeItemId = null;
            let modalAction = null;
            let currentEditingFileId = null; 
            let newFileType = null; 
            let viewMode = 'grid'; 
            let sortConfig = { key: 'name', order: 'asc' }; 
            let expandedFolders = new Set();
            expandedFolders.add(0);
            let dragCounter = 0;
            
            // Clipboard for Cut/Copy/Paste
            let clipboard = null; 
            
            // Move Confirmation Variables
            let pendingMove = null;
            let loadingCount = 0;
            
            // Search Debounce
            let searchTimeout = null;

            if (!localStorage.getItem('kerp_drive_welcome_seen')) { $('#welcome-modal').removeClass('hidden').addClass('flex'); }
            $('#btn-welcome-close').on('click', function() { localStorage.setItem('kerp_drive_welcome_seen', 'true'); $('#welcome-modal').addClass('hidden').removeClass('flex'); });

            function parseSize(sizeStr) {
                if (!sizeStr || sizeStr === '--') return 0;
                const units = { 'B': 1, 'KB': 1024, 'MB': 1024*1024, 'GB': 1024*1024*1024 };
                const match = sizeStr.match(/(\d+\.?\d*)\s*(\w+)/);
                if (!match) return 0;
                return parseFloat(match[1]) * (units[match[2].toUpperCase()] || 0);
            }

            function parseDate(dateStr) {
                if (!dateStr) return 0;
                const p = dateStr.split('.');
                return new Date(p[2], p[1]-1, p[0]).getTime();
            }

            function showLoading(show, text = 'Verarbeite...') {
                if(show) {
                    loadingCount++;
                    $('#loading-text').text(text);
                    $('#loading-overlay').removeClass('hidden');
                } else {
                    loadingCount--;
                    if(loadingCount <= 0) {
                        loadingCount = 0;
                        $('#loading-overlay').addClass('hidden');
                    }
                }
            }

            function reloadCurrentFolder() {
                loadFolder(currentFolderId === null ? 0 : currentFolderId);
            }

            function getIdForPath(path) {
                path = path.replace(/\\/g, '/');
                if (pathToIdMap.hasOwnProperty(path)) return pathToIdMap[path];
                const newId = idCounter++;
                pathToIdMap[path] = newId;
                idToPathMap[newId] = path;
                return newId;
            }
            
            function getApiUrl(action) {
                let url = window.location.href.split('#')[0]; 
                const u = new URL(url);
                u.searchParams.set('action', action);
                if (window.location.search.includes('share_access=true')) {
                    u.searchParams.set('share_access', 'true');
                }
                const urlParams = new URLSearchParams(window.location.search);
                if (urlParams.has('share_id')) {
                    u.searchParams.set('share_id', urlParams.get('share_id'));
                }
                return u.toString();
            }

            function loadFolder(folderId) {
                const path = idToPathMap[folderId];
                if (!path) return;

                showLoading(true, 'Lade Ordner...');
                
                $.ajax({
                    url: getApiUrl('scan') + '&dir=' + encodeURIComponent(path),
                    dataType: 'json',
                    success: function(data) {
                        if (data.error) {
                            showNotification(data.error, true);
                        } else {
                            const scannedFolderPaths = new Set();
                            mockFiles = data.map(f => {
                                const fId = getIdForPath(f.path);
                                if(f.type === 'folder') scannedFolderPaths.add(fId);
                                return { ...f, id: fId, parent: folderId };
                            });
                            allFolders = allFolders.filter(f => {
                                if (f.parent === folderId) {
                                    return scannedFolderPaths.has(f.id);
                                }
                                return true;
                            });
                            mockFiles.forEach(f => {
                                if (f.type === 'folder') {
                                    const existing = allFolders.find(af => af.id === f.id);
                                    if (!existing) {
                                        allFolders.push({
                                            id: f.id,
                                            name: f.name,
                                            parent: folderId,
                                            path: f.path,
                                            hasChildren: true, 
                                            loaded: false
                                        });
                                    }
                                }
                            });
                            const parentFolderObj = allFolders.find(af => af.id === folderId);
                            if (parentFolderObj) {
                                parentFolderObj.loaded = true;
                                const hasSubFolders = mockFiles.some(f => f.type === 'folder');
                                parentFolderObj.hasChildren = hasSubFolders; 
                            }
                            currentFolderId = folderId;
                            renderFiles();
                            renderSidebarTree();
                        }
                    },
                    error: (xhr) => {
                        const err = xhr.responseJSON ? xhr.responseJSON.error : "Fehler beim Laden";
                        showNotification(err, true);
                    },
                    complete: () => showLoading(false)
                });
            }

            // --- Search Action ---
            function searchFiles(query) {
                 const path = idToPathMap[currentFolderId];
                 showLoading(true, 'Suche...');
                 
                 $.ajax({
                    url: getApiUrl('search') + '&dir=' + encodeURIComponent(path) + '&q=' + encodeURIComponent(query),
                    dataType: 'json',
                    success: function(data) {
                        if (data.error) {
                            showNotification(data.error, true);
                        } else {
                            mockFiles = data.map(f => {
                                const fId = getIdForPath(f.path);
                                return { ...f, id: fId, parent: currentFolderId }; 
                            });
                            renderFiles();
                        }
                    },
                    error: (xhr) => {
                        const err = xhr.responseJSON ? xhr.responseJSON.error : "Fehler bei der Suche";
                        showNotification(err, true);
                    },
                    complete: () => showLoading(false)
                 });
            }
            
            $('#search-input').on('input', function() {
                const query = $(this).val();
                clearTimeout(searchTimeout);
                if (query.length === 0) {
                    loadFolder(currentFolderId);
                    return;
                }
                searchTimeout = setTimeout(() => {
                    searchFiles(query);
                }, 500);
            });

            // --- Server Actions ---
            function executeAction(action, data, successMsg, callback) {
                showLoading(true, 'Verarbeite...');
                let moveData = null;
                if (action === 'move' && pendingMove) {
                     moveData = { ...pendingMove };
                }

                $.post(getApiUrl(action), data, function(resp) {
                    if (resp.error) showNotification(resp.error, true);
                    else {
                        if (successMsg) showNotification(successMsg);
                        if (callback) {
                             callback(resp, moveData);
                        } else {
                            reloadCurrentFolder();
                        }
                    }
                }, 'json').fail((xhr) => {
                    const err = xhr.responseJSON ? xhr.responseJSON.error : "Server Fehler";
                    showNotification(err, true);
                }).always(() => showLoading(false));
            }

            // --- Upload Logic ---
            function uploadFiles(files) {
                if (files.length === 0) return;
                $('#upload-panel').removeClass('hidden');
                $('#upload-list').empty(); 
                
                const formData = new FormData();
                formData.append('target', idToPathMap[currentFolderId]);
                
                Array.from(files).forEach((file, index) => {
                    const id = `up-${index}`;
                    $('#upload-list').append(`
                        <div class="px-4 py-2 border-b border-slate-100 last:border-0">
                            <div class="flex justify-between mb-1 text-xs">
                                <span class="truncate max-w-[150px] font-medium">${file.name}</span>
                                <span id="${id}-pct" class="text-blue-600">0%</span>
                            </div>
                            <div class="w-full bg-slate-100 rounded-full h-1.5 overflow-hidden">
                                <div id="${id}-bar" class="bg-blue-600 h-full w-0 transition-all"></div>
                            </div>
                        </div>
                    `);
                    formData.append('files[]', file);
                });

                $.ajax({
                    xhr: function() {
                        var xhr = new window.XMLHttpRequest();
                        xhr.upload.addEventListener("progress", function(evt) {
                            if (evt.lengthComputable) {
                                var percentComplete = Math.round((evt.loaded / evt.total) * 100);
                                $('[id$="-bar"]').css('width', percentComplete + '%');
                                $('[id$="-pct"]').text(percentComplete + '%');
                            }
                        }, false);
                        return xhr;
                    },
                    url: getApiUrl('upload'),
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(resp) {
                        if(resp.success) {
                            $('[id$="-pct"]').text('Fertig').addClass('text-green-600');
                            $('[id$="-bar"]').addClass('bg-green-500');
                            reloadCurrentFolder();
                            setTimeout(() => { $('#upload-panel').addClass('hidden'); }, 3000);
                        } else {
                            showNotification("Fehler: " + resp.error, true);
                        }
                    },
                    error: (xhr) => {
                        const err = xhr.responseJSON ? xhr.responseJSON.error : "Upload fehlgeschlagen";
                        showNotification(err, true);
                        $('#upload-panel').addClass('hidden');
                    }
                });
            }

            function saveCurrentFile() {
                const content = $('#editor-content').val();
                const item = mockFiles.find(f => f.id === currentEditingFileId);
                if(item) executeAction('save_file', { path: item.path, content: content }, "Datei gespeichert");
            }

            $('#btn-upload').on('click', () => $('#file-input').click());
            $('#file-input').on('change', function() { uploadFiles(this.files); });
            $('#btn-close-upload').on('click', () => $('#upload-panel').addClass('hidden'));

            // Drag & Drop (OS Files)
            $('body').on('dragenter', (e) => { 
                e.preventDefault(); 
                if(e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.types && Array.from(e.originalEvent.dataTransfer.types).includes("Files")) {
                    if (perms.upload) {
                        dragCounter++;
                        $('#drop-zone-overlay').removeClass('hidden').addClass('flex');
                    }
                }
            });
            $('body').on('dragover', (e) => { e.preventDefault(); });
            $('body').on('dragleave', (e) => { 
                e.preventDefault(); 
                if(dragCounter > 0) dragCounter--;
                if(dragCounter === 0) $('#drop-zone-overlay').addClass('hidden').removeClass('flex');
            });
            $('body').on('drop', (e) => {
                e.preventDefault(); 
                dragCounter = 0;
                $('#drop-zone-overlay').addClass('hidden').removeClass('flex');
                if (perms.upload && e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files.length > 0) {
                    uploadFiles(e.originalEvent.dataTransfer.files);
                }
            });

            // MANAGE SHARES LOGIC (NEW)
            $('#btn-manage-shares').click(function() {
                $('#manage-shares-modal').removeClass('hidden').addClass('flex');
                loadSharesList();
            });
            $('.modal-close-manage').click(function() {
                $('#manage-shares-modal').addClass('hidden').removeClass('flex');
            });
            
            function loadSharesList() {
                const tbody = $('#shares-list-body');
                tbody.empty();
                $('#no-shares-msg').addClass('hidden');
                
                $.getJSON(getApiUrl('list_shares'), function(data) {
                    if (Object.keys(data).length === 0) {
                        $('#no-shares-msg').removeClass('hidden');
                        return;
                    }
                    $.each(data, function(id, share) {
                        const created = share.created ? share.created.split(' ')[0] : '-';
                        const expiry = share.expires || '-';
                        const hasPass = share.password ? '<i data-lucide="lock" class="w-4 h-4 text-green-500 mx-auto"></i>' : '<span class="text-slate-300">-</span>';
                        const isExpired = share.expires && new Date(share.expires) < new Date();
                        const statusClass = isExpired ? 'text-red-500 line-through' : 'text-slate-700 font-medium';
                        
                        const row = `
                            <tr class="hover:bg-slate-50 border-b border-slate-50 last:border-0">
                                <td class="px-4 py-3">
                                    <div class="${statusClass} truncate max-w-[200px]" title="${share.path}">${share.path}</div>
                                    <div class="text-xs text-slate-400 mt-0.5 font-mono">ID: ${id}</div>
                                </td>
                                <td class="px-4 py-3 text-xs text-slate-500">${created}</td>
                                <td class="px-4 py-3 text-xs ${isExpired ? 'text-red-500 font-bold' : 'text-slate-500'}">${expiry}</td>
                                <td class="px-4 py-3 text-center">${hasPass}</td>
                                <td class="px-4 py-3 text-right">
                                    <button class="btn-copy-link-share p-2 text-slate-500 hover:bg-blue-50 hover:text-blue-600 rounded-lg transition-colors mr-1" data-id="${id}" title="Link kopieren">
                                        <i data-lucide="link" class="w-4 h-4"></i>
                                    </button>
                                    <button class="btn-delete-share p-2 text-red-500 hover:bg-red-50 rounded-lg transition-colors" data-id="${id}" title="Freigabe löschen">
                                        <i data-lucide="trash-2" class="w-4 h-4"></i>
                                    </button>
                                </td>
                            </tr>
                        `;
                        tbody.append(row);
                    });
                    lucide.createIcons();
                });
            }
            
            // Share Search Logic (NEW)
            $('#share-search-input').on('keyup', function() {
                const term = $(this).val().toLowerCase();
                $('#shares-list-body tr').each(function() {
                    const path = $(this).find('td:first-child div:first-child').text().toLowerCase();
                    const id = $(this).find('td:first-child div:last-child').text().toLowerCase();
                    if (path.includes(term) || id.includes(term)) {
                        $(this).removeClass('hidden');
                    } else {
                        $(this).addClass('hidden');
                    }
                });
            });
            
            $(document).on('click', '.btn-delete-share', function() {
                if(!confirm("Möchten Sie diese Freigabe wirklich löschen?")) return;
                const id = $(this).data('id');
                $.post(getApiUrl('delete_share'), { id: id }, function(resp) {
                    if(resp.success) loadSharesList();
                    else showNotification("Fehler beim Löschen", true);
                }, 'json');
            });

            $(document).on('click', '.btn-copy-link-share', function() {
                const id = $(this).data('id');
                const url = window.location.origin + window.location.pathname + '?share_id=' + id;
                const $temp = $("<input>");
                $("body").append($temp);
                $temp.val(url).select();
                document.execCommand("copy");
                $temp.remove();
                showNotification("Link kopiert");
            });

            // Share Button Logic (NEW)
            $('#btn-share-folder').click(function() {
                $('#share-pass').val('');
                $('#share-expiry').val('');
                $('#share-result-box').addClass('hidden');
                $('#perm-upload').prop('checked', false);
                $('#perm-move').prop('checked', false);
                $('#perm-delete').prop('checked', false);
                $('#share-modal').removeClass('hidden').addClass('flex');
            });

            $('.modal-close-share').click(function() {
                $('#share-modal').addClass('hidden').removeClass('flex');
            });

            $('#btn-generate-share').click(function() {
                const path = idToPathMap[currentFolderId];
                const pass = $('#share-pass').val();
                const expiry = $('#share-expiry').val();
                const pUpload = $('#perm-upload').is(':checked');
                const pMove = $('#perm-move').is(':checked');
                const pDelete = $('#perm-delete').is(':checked');
                
                const btn = $(this);
                const originalText = btn.html();
                btn.html('<div class="loader mr-2 inline-block"></div> Erstelle...');

                $.post(getApiUrl('create_share'), { 
                    path: path, 
                    password: pass, 
                    expiry: expiry,
                    perm_upload: pUpload,
                    perm_move: pMove,
                    perm_delete: pDelete
                }, function(data) {
                    btn.html(originalText);
                    if (data.success && data.share_id) {
                        const shareUrl = window.location.origin + window.location.pathname + '?share_id=' + data.share_id;
                        $('#share-url-result').val(shareUrl);
                        $('#share-result-box').removeClass('hidden');
                        showNotification("Freigabe erfolgreich erstellt");
                    } else {
                        showNotification(data.error || "Fehler beim Erstellen", true);
                    }
                }, 'json').fail(function() {
                    btn.html(originalText);
                    showNotification("Server Fehler", true);
                });
            });

            $('#btn-copy-share').click(function() {
                $('#share-url-result').select();
                document.execCommand('copy');
                showNotification("Link kopiert");
            });

            // Context/Modals
            $('.menu-action').on('click', function() {
                const action = $(this).data('action');
                const item = mockFiles.find(f => f.id === activeItemId);
                if (!item) return;
                
                if (action === 'open-onlyoffice') {
                    const editorUrl = getApiUrl('onlyoffice_editor') + '&token=' + encodeURIComponent(item.token);
                    window.open(editorUrl, '_blank');
                }
                else if (action === 'delete') {
                    $('#delete-modal-text').html(`Sind Sie sicher, dass Sie <strong class="text-slate-900 break-all">"${item.name}"</strong> löschen möchten?`);
                    $('#delete-modal').removeClass('hidden').addClass('flex');
                } else if (action === 'rename') {
                    modalAction = 'rename'; $('#modal-title').text('Umbenennen'); $('#modal-input').val(item.name);
                    $('#modal-container').removeClass('hidden').addClass('flex');
                } else if (action === 'download') {
                    window.location.href = getApiUrl('download') + '&token=' + encodeURIComponent(item.token);
                } else if (action === 'copy-link') {
                    const safeEncodedPath = encodeURIComponent(btoa(unescape(encodeURIComponent(item.path))));
                    const url = window.location.origin + window.location.pathname + '?action=download&encoded=' + safeEncodedPath; 
                    const $temp = $("<input>");
                    $("body").append($temp);
                    $temp.val(url).select();
                    document.execCommand("copy");
                    $temp.remove();
                    showNotification("Link kopiert");
                } else if (action === 'zip') {
                     executeAction('zip', { path: item.path }, "Archiv erstellt");
                } else if (action === 'unzip') {
                     executeAction('unzip', { path: item.path }, "Entpackt");
                } 
                // COPY & CUT Logic
                else if (action === 'copy') {
                    clipboard = { mode: 'copy', path: item.path, name: item.name };
                    showNotification("Kopiert: " + item.name);
                    $('#btn-paste').removeClass('hidden');
                }
                else if (action === 'cut') {
                    clipboard = { mode: 'cut', path: item.path, name: item.name };
                    showNotification("Ausgeschnitten: " + item.name);
                    $('#btn-paste').removeClass('hidden');
                }
            });

            // PASTE LOGIC
            $('#btn-paste').click(function() {
                if (!clipboard) return;
                
                const targetPath = idToPathMap[currentFolderId];
                
                if (clipboard.mode === 'copy') {
                    executeAction('copy', { path: clipboard.path, target: targetPath }, "Eingefügt (Kopie)");
                } else if (clipboard.mode === 'cut') {
                    executeAction('move', { path: clipboard.path, target: targetPath }, "Eingefügt (Verschoben)");
                    // Clear clipboard after cut/paste
                    clipboard = null;
                    $(this).addClass('hidden');
                }
            });

            // Delete Modal Handlers
            $('#delete-confirm').on('click', () => {
                const item = mockFiles.find(f => f.id === activeItemId);
                if(item) executeAction('delete', { path: item.path }, "Element gelöscht");
                $('#delete-modal').addClass('hidden').removeClass('flex');
            });
            $('#delete-cancel').on('click', () => $('#delete-modal').addClass('hidden').removeClass('flex'));

            // Rename/Create Modal Handlers
            $('#modal-confirm').on('click', () => {
                const val = $('#modal-input').val().trim();
                if (!val) return;
                
                if (modalAction === 'rename') {
                    const item = mockFiles.find(f => f.id === activeItemId);
                    executeAction('rename', { path: item.path, name: val }, "Umbenannt");
                } else if (modalAction === 'new') {
                    executeAction('create_folder', { parent: idToPathMap[currentFolderId], name: val }, "Ordner erstellt");
                } else if (modalAction === 'new_file') {
                    executeAction('create_file', { path: idToPathMap[currentFolderId], name: val, type: newFileType }, "Datei erstellt");
                }
                
                $('#modal-container').addClass('hidden').removeClass('flex');
            });
            $('#modal-cancel, #modal-close-x').on('click', () => $('#modal-container').addClass('hidden').removeClass('flex'));
            $('#btn-new-folder').on('click', () => {
                modalAction = 'new'; $('#modal-title').text('Neuer Ordner'); $('#modal-input').val('');
                $('#modal-container').removeClass('hidden').addClass('flex');
            });
            
            // New File Handlers
            $('#btn-new-word').on('click', () => {
                modalAction = 'new_file'; newFileType = 'docx'; $('#modal-title').text('Neues Word-Dokument'); $('#modal-input').val('Neues Dokument');
                $('#modal-container').removeClass('hidden').addClass('flex');
            });
            $('#btn-new-excel').on('click', () => {
                modalAction = 'new_file'; newFileType = 'xlsx'; $('#modal-title').text('Neue Excel-Tabelle'); $('#modal-input').val('Neue Tabelle');
                $('#modal-container').removeClass('hidden').addClass('flex');
            });

            // Move Confirmation Handlers
            $('#move-confirm').on('click', () => {
                if (pendingMove) {
                    executeAction('move', { path: pendingMove.sourcePath, target: pendingMove.targetPath }, "Verschoben", function(resp, safeMoveData) {
                        if (safeMoveData && safeMoveData.type === 'folder') {
                            const folderInTree = allFolders.find(f => f.id === safeMoveData.sourceId);
                            if (folderInTree) {
                                // Update parent ID in state
                                folderInTree.parent = safeMoveData.targetId;
                                
                                // Update Path recursively in state to keep it clickable
                                const oldPath = safeMoveData.sourcePath;
                                const newParentPath = idToPathMap[safeMoveData.targetId];
                                const folderName = folderInTree.name;
                                const newPath = newParentPath + (newParentPath.endsWith('/') ? '' : '/') + folderName;
                                updatePathInState(folderInTree.id, oldPath, newPath);
                            }
                        }
                        renderSidebarTree();
                        reloadCurrentFolder(); // Refresh logic fixed: Reload view after move callback
                    });
                }
                $('#move-modal').addClass('hidden').removeClass('flex');
                pendingMove = null;
            });
            $('#move-cancel').on('click', () => {
                $('#move-modal').addClass('hidden').removeClass('flex');
                pendingMove = null;
            });

            // Helper to update paths recursively in local state
            function updatePathInState(rootId, oldBasePath, newBasePath) {
                const folder = allFolders.find(f => f.id === rootId);
                if(folder) {
                    folder.path = newBasePath;
                }
                idToPathMap[rootId] = newBasePath;
                delete pathToIdMap[oldBasePath];
                pathToIdMap[newBasePath] = rootId;

                const children = allFolders.filter(f => f.parent === rootId);
                children.forEach(child => {
                    const childOldPath = child.path;
                    const childNewPath = newBasePath + '/' + child.name;
                    updatePathInState(child.id, childOldPath, childNewPath);
                });
            }

            // Editor Save
            $('#btn-editor-save').on('click', () => {
                const content = $('#editor-content').val();
                const item = mockFiles.find(f => f.id === currentEditingFileId);
                executeAction('save_file', { path: item.path, content: content }, "Datei gespeichert");
            });
            $('#btn-editor-cancel, #btn-close-editor').click(() => {
                $('#text-editor-modal').addClass('hidden');
                $('#editor-dialog').removeClass('editor-full');
                $('#expand-icon').attr('data-lucide', 'maximize-2');
                lucide.createIcons();
            });

            // Standard Navigation
            function toggleSidebar() {
                const sidebar = $('#sidebar');
                const backdrop = $('#mobile-backdrop');
                if (sidebar.hasClass('-translate-x-full')) {
                    sidebar.removeClass('-translate-x-full'); backdrop.removeClass('hidden');
                } else {
                    sidebar.addClass('-translate-x-full'); backdrop.addClass('hidden');
                }
            }
            $('#btn-mobile-menu, #btn-close-sidebar, #mobile-backdrop').on('click', toggleSidebar);

            // Item Click
            $(document).on('click', '.file-item', function(e) {
                if ($(e.target).closest('.btn-more').length) return;
                const id = $(this).data('id');
                const item = mockFiles.find(f => f.id === id);
                if (item.type === 'folder') {
                    loadFolder(id);
                } else if (['txt', 'md', 'js', 'html', 'css', 'json', 'xml', 'php', 'log'].includes(item.extension)) {
                    if (item.content === null) {
                        showNotification("Datei ist zu groß für den Editor (> 2MB)", true);
                    } else {
                        currentEditingFileId = id;
                        $('#editor-filename').text(item.name);
                        $('#editor-content').val(item.content);
                        $('#text-editor-modal').removeClass('hidden').addClass('flex');
                    }
                } 
                // REMOVED: Direct Office Viewer Click Logic
                else if (item.extension === 'pdf') {
                    $('#preview-pdf-frame').attr('src', item.url);
                    $('#preview-content-img').addClass('hidden');
                    $('#preview-content-pdf').removeClass('hidden');
                    $('#image-preview-modal').removeClass('hidden').addClass('flex');
                } else if (['jpg','png','gif', 'jpeg', 'webp', 'svg', 'bmp', 'ico', 'tiff'].includes(item.extension)) {
                    $('#preview-image').attr('src', item.url);
                    $('#preview-content-pdf').addClass('hidden');
                    $('#preview-content-img').removeClass('hidden');
                    $('#image-preview-modal').removeClass('hidden').addClass('flex');
                }
            });
            
            $('#btn-close-preview, #image-preview-modal').on('click', function(e) {
                if (e.target !== this && !$(e.target).closest('#btn-close-preview').length) return;
                $('#image-preview-modal').addClass('hidden').removeClass('flex');
                $('#preview-pdf-frame').attr('src', ''); 
            });

            // Drag & Drop Init
            function initDraggables() {
                $(".file-item").draggable({
                    revert: "invalid",
                    helper: function() { 
                        const name = $(this).find('span, .truncate').first().text(); 
                        return $(`<div class="bg-white border px-3 py-2 rounded shadow z-50 text-sm font-bold">${name}</div>`); 
                    },
                    opacity: 0.8, appendTo: "body", zIndex: 1000, cursorAt: { top: 10, left: 10 }
                });
                
                // Only allow dropping if move permission is granted
                if (perms.move) {
                    $(".file-item[data-type='folder'], .tree-node").droppable({
                        accept: ".file-item", hoverClass: "drop-hover", tolerance: "pointer",
                        drop: function(e, ui) {
                            const draggedId = ui.draggable.data("id");
                            const targetId = $(this).data("id");
                            const source = mockFiles.find(f => f.id === draggedId);
                            let targetPath = idToPathMap[targetId];
                            
                            if (source && targetPath && source.path !== targetPath) {
                                 if (targetPath.startsWith(source.path)) { showNotification("Ungültiges Ziel", true); return; }
                                 // Avoid drop on self parent
                                 if (source.parent === targetId) return;
                                 
                                 // Trigger confirmation modal
                                 const targetName = allFolders.find(f => f.id === targetId)?.name || 'Ordner';
                                 $('#move-modal-text').text(`Möchten Sie "${source.name}" in "${targetName}" verschieben?`);
                                 pendingMove = { sourcePath: source.path, targetPath: targetPath, sourceId: source.id, targetId: targetId, type: source.type };
                                 $('#move-modal').removeClass('hidden').addClass('flex');
                            }
                        }
                    });
                }
            }

            function updateViewToggleUI() {
                const activeClass = "bg-white shadow-sm text-blue-600";
                const inactiveClass = "text-slate-400 hover:text-slate-600";
                if(viewMode === 'grid') {
                    $('#view-grid').removeClass(inactiveClass).addClass(activeClass);
                    $('#view-list').removeClass(activeClass).addClass(inactiveClass);
                } else {
                    $('#view-list').removeClass(inactiveClass).addClass(activeClass);
                    $('#view-grid').removeClass(activeClass).addClass(inactiveClass);
                }
            }
            
            $('#view-grid').click(() => { viewMode = 'grid'; updateViewToggleUI(); renderFiles(); });
            $('#view-list').click(() => { viewMode = 'list'; updateViewToggleUI(); renderFiles(); });

            function showNotification(msg, isError = false) {
                const toast = $('#notification-toast');
                toast.find('#toast-message').text(msg);
                if(isError) toast.addClass('bg-red-50 text-red-600').removeClass('bg-slate-800 text-white border-slate-700');
                else toast.removeClass('bg-red-50 text-red-600').addClass('bg-slate-800 text-white border-slate-700');
                
                // FIXED: Use toast-specific animation
                toast.removeClass('hidden').addClass('animate-toast-in');
                setTimeout(() => toast.addClass('hidden'), 3000);
            }
            
            function renderFiles() {
                const container = $('#file-container').empty();
                let files = [...mockFiles];
                const search = $('#search-input').val().toLowerCase();
                if(search) files = files.filter(f => f.name.toLowerCase().includes(search));
                files.sort((a,b) => {
                    let vA = a[sortConfig.key], vB = b[sortConfig.key];
                    if(a.type !== b.type) return a.type === 'folder' ? -1 : 1;
                    return (vA < vB ? -1 : 1) * (sortConfig.order === 'asc' ? 1 : -1);
                });

                if(files.length === 0) container.html('<div class="col-span-full py-10 text-center text-slate-400">Leer</div>');

                if (viewMode === 'grid') {
                    // FIXED: added 'content-start' to prevent objects from spreading vertically in flex container
                    container.removeClass('flex flex-col').addClass('grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-4 content-start');
                    $('#list-header').addClass('hidden').removeClass('grid');
                } else {
                    container.addClass('flex flex-col').removeClass('grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8 gap-4');
                    $('#list-header').removeClass('hidden').addClass('grid');
                    updateSortHeaderUI();
                }

                files.forEach(item => {
                    const icon = getIcon(item);
                    let iconHtml;
                    const isImage = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico', 'tiff'].includes(item.extension);
                    
                    if (viewMode === 'grid') {
                        const isFolder = item.type === 'folder';
                        
                        if (isFolder) {
                            // Custom Folder Look (Blue Solid Flat)
                            iconHtml = `
                            <div class="w-16 h-12 relative flex items-center justify-center mb-1 group-hover:scale-105 transition-transform">
                                <svg viewBox="0 0 100 80" class="w-full h-full fill-blue-400 drop-shadow-sm">
                                    <path d="M0 10 C0 4.477 4.477 0 10 0 L35 0 L45 10 L90 10 C95.523 10 100 14.477 100 20 L100 70 C100 75.523 95.523 80 90 80 L10 80 C4.477 80 0 75.523 0 70 Z" />
                                </svg>
                            </div>`;
                        } else if (isImage && item.url) {
                            // Image Thumbnail
                            iconHtml = `
                            <div class="w-14 h-14 bg-slate-100 rounded-lg shadow-sm overflow-hidden relative mb-2 group-hover:scale-105 transition-transform border border-slate-200">
                                <img src="${item.url}" class="w-full h-full object-cover" alt="${item.name}" loading="lazy">
                            </div>`;
                        } else {
                            // File Document Look
                            let bandColor = 'bg-slate-400';
                            if (['php'].includes(item.extension)) bandColor = 'bg-orange-500';
                            else if (['js'].includes(item.extension)) bandColor = 'bg-yellow-400';
                            else if (['html'].includes(item.extension)) bandColor = 'bg-orange-600';
                            else if (['css'].includes(item.extension)) bandColor = 'bg-blue-500';
                            else if (['pdf'].includes(item.extension)) bandColor = 'bg-red-500';
                            else if (['zip','rar'].includes(item.extension)) bandColor = 'bg-yellow-600';
                            else if (['txt'].includes(item.extension)) bandColor = 'bg-gray-400';
                            // Office Colors
                            else if (['doc', 'docx'].includes(item.extension)) bandColor = 'bg-blue-700';
                            else if (['xls', 'xlsx', 'csv'].includes(item.extension)) bandColor = 'bg-green-600';
                            else if (['ppt', 'pptx'].includes(item.extension)) bandColor = 'bg-orange-600';

                            iconHtml = `
                            <div class="relative w-14 h-20 bg-white rounded-lg shadow-sm border border-slate-200 overflow-hidden flex flex-col mb-2 group-hover:scale-105 transition-transform">
                                <div class="absolute top-0 right-0 w-0 h-0 border-l-[16px] border-l-transparent border-t-[16px] border-t-slate-200"></div>
                                <div class="flex-1 flex items-center justify-center mt-2">
                                    <i data-lucide="${icon}" class="w-8 h-8 text-slate-400"></i>
                                </div>
                                <div class="w-full ${bandColor} text-white text-[10px] font-bold text-center py-1 uppercase tracking-wider leading-none">
                                    ${item.extension}
                                </div>
                            </div>`;
                        }
                    } else {
                        const colorClass = item.type === 'folder' ? 'text-blue-600' : 'text-slate-400';
                        iconHtml = `<i data-lucide="${icon}" class="w-5 h-5 ${colorClass}"></i>`;
                    }
                    
                    let html = `
                        <div class="file-item group ${viewMode === 'grid' ? 'flex flex-col items-center p-2 hover:bg-slate-100 rounded-xl transition-colors cursor-pointer relative' : 'px-4 py-2 border-b bg-white hover:bg-slate-50 cursor-pointer grid grid-cols-table items-center transition-colors'}" data-id="${item.id}" data-type="${item.type}">
                            ${viewMode === 'grid' ? `<button class="btn-more absolute top-1 right-1 opacity-0 group-hover:opacity-100 p-1 hover:bg-slate-200 rounded text-slate-500 hover:text-slate-700 z-10"><i data-lucide="more-vertical" class="w-4 h-4"></i></button>` : ''}
                            ${viewMode === 'grid' ? iconHtml : `<div class="flex items-center gap-3 min-w-0"><div class="shrink-0">${iconHtml}</div><span class="truncate text-sm font-medium text-slate-700">${item.name}</span></div>`}
                            ${viewMode === 'grid' ? `<div class="text-xs font-medium text-center truncate w-full px-1 text-slate-700 mt-1" title="${item.name}">${item.name}</div>` : ''}
                            ${viewMode === 'list' ? `
                                <div class="text-xs text-slate-500 hide-mobile">${item.size}</div>
                                <div class="text-xs text-slate-500 hide-mobile uppercase">${item.extension}</div>
                                <div class="text-xs text-slate-500 hide-mobile">${item.date}</div>
                                <div class="text-right"><button class="btn-more p-1 hover:bg-slate-200 rounded text-slate-400 hover:text-slate-600"><i data-lucide="more-vertical" class="w-4 h-4"></i></button></div>
                            ` : ''}
                        </div>`;
                    container.append(html);
                });
                lucide.createIcons();
                initDraggables();
                updateBreadcrumb();
            }

            function updateSortHeaderUI() {
                $('.sort-header').removeClass('active text-blue-600'); 
                // Reset rotation
                $('.sort-icon').removeClass('rotate-180').css('opacity', '0');
                
                const active = $(`.sort-header[data-sort="${sortConfig.key}"]`); 
                active.addClass('active text-blue-600');
                
                // Show and rotate based on order
                const icon = active.find('.sort-icon');
                icon.css('opacity', '1');
                if (sortConfig.order === 'desc') {
                    icon.addClass('rotate-180');
                }
            }

            function getIcon(item) {
                if (item.type === 'folder') return 'folder';
                if (['jpg','png','gif', 'jpeg', 'webp', 'svg', 'bmp', 'ico', 'tiff'].includes(item.extension)) return 'image';
                if (item.extension === 'pdf') return 'file-text';
                if (['txt','log','md','php','html','css','js'].includes(item.extension)) return 'file-code';
                if (['zip','rar','7z','tar','gz'].includes(item.extension)) return 'archive';
                // Office Icons
                if (['doc', 'docx'].includes(item.extension)) return 'file-text';
                if (['xls', 'xlsx', 'csv'].includes(item.extension)) return 'sheet';
                if (['ppt', 'pptx'].includes(item.extension)) return 'presentation';
                return 'file';
            }

            function updateBreadcrumb() {
                const nav = $('#breadcrumb').empty();
                nav.append(`<span class="breadcrumb-nav hover:text-blue-600 cursor-pointer" data-id="0">Home</span>`);
                if (currentFolderId !== 0 && idToPathMap[currentFolderId]) {
                    const currentP = idToPathMap[currentFolderId];
                    const root = rootPathStr.replace(/\\/g, '/');
                    const normalizedCurrent = currentP.replace(/\\/g, '/');
                    if (normalizedCurrent.startsWith(root) && normalizedCurrent !== root) {
                        const relPath = normalizedCurrent.substring(root.length);
                        const parts = relPath.split('/').filter(p => p);
                        let buildPath = root;
                        parts.forEach((part, index) => {
                            buildPath += '/' + part;
                            nav.append(`<i data-lucide="chevron-right" class="w-3 h-3 text-slate-400 mx-1 inline"></i>`);
                            const isLast = index === parts.length - 1;
                            if (isLast) nav.append(`<span class="text-slate-800 font-medium">${part}</span>`);
                            else {
                                const partId = getIdForPath(buildPath);
                                nav.append(`<span class="breadcrumb-nav hover:text-blue-600 cursor-id="${partId}">${part}</span>`);
                            }
                        });
                    }
                }
                lucide.createIcons();
            }

            function renderSidebarTree() {
                const tree = $('#sidebar-tree').empty();
                const buildTree = (parentId, level) => {
                    const children = allFolders.filter(f => f.parent === parentId);
                    children.sort((a,b) => a.name.localeCompare(b.name));
                    children.forEach(f => {
                        const isExpanded = expandedFolders.has(f.id);
                        const isCurrent = currentFolderId === f.id;
                        // Always allow toggle
                        const iconClass = isExpanded ? 'rotate-180' : '';
                        const toggleStyle = isExpanded ? 'transform: rotate(90deg);' : '';
                        
                        const toggleIcon = `<i data-lucide="chevron-right" class="w-4 h-4 text-slate-400 hover:text-slate-600 toggle-icon mr-1 transition-transform duration-200" style="${toggleStyle}"></i>`;
                        
                        const node = $(`<div class="select-none"><div class="tree-node flex items-center px-2 py-1.5 rounded-lg cursor-pointer transition-colors ${isCurrent ? 'bg-blue-100 text-blue-700 font-medium' : 'text-slate-600 hover:bg-slate-50'}" style="padding-left: ${level * 12 + 8}px" data-id="${f.id}"><div class="toggle-wrapper" data-id="${f.id}">${toggleIcon}</div><i data-lucide="${isCurrent ? 'folder-open' : 'folder'}" class="w-4 h-4 mr-2 ${isCurrent ? 'text-blue-600' : 'text-blue-400'}"></i><span class="truncate text-sm">${f.name}</span></div></div>`);
                        tree.append(node);
                        if (isExpanded) buildTree(f.id, level + 1);
                    });
                };
                const rootNode = $(`<div class="tree-node flex items-center px-2 py-1.5 mb-1 rounded-lg cursor-pointer ${currentFolderId === 0 ? 'bg-blue-100 text-blue-700 font-medium' : 'text-slate-600 hover:bg-slate-50'}" data-id="0"><span class="w-4 h-4 mr-1"></span><i data-lucide="home" class="w-4 h-4 mr-2"></i><span class="text-sm">Home</span></div>`);
                tree.append(rootNode);
                buildTree(0, 0);

                $(".toggle-wrapper").on('click', function(e) {
                    e.stopPropagation();
                    const id = $(this).data('id');
                    toggleSidebarFolder(id);
                });
                
                // Only allow dropping on tree if move permission granted
                if (perms.move) {
                    $(".tree-node").droppable({
                        accept: ".file-item", hoverClass: "drop-hover",
                        drop: function(e, ui) {
                            const draggedId = ui.draggable.data("id");
                            const targetId = $(this).data("id");
                            const source = mockFiles.find(f => f.id === draggedId);
                            const targetPath = idToPathMap[targetId];
                            if (source && targetPath && source.path !== targetPath) {
                                 if (targetPath.startsWith(source.path)) { showNotification("Ungültiges Ziel", true); return; }
                                 executeAction('move', { path: source.path, target: targetPath }, "Verschoben");
                            }
                        }
                    });
                }
                lucide.createIcons();
            }
            
            function toggleSidebarFolder(id) {
                const folder = allFolders.find(f => f.id === id);
                if (expandedFolders.has(id)) { 
                    expandedFolders.delete(id); renderSidebarTree(); 
                } else {
                    expandedFolders.add(id);
                    if (folder && !folder.loaded) {
                         const path = idToPathMap[id];
                         // FIX: Use getApiUrl instead of window.location.href to ensure consistency with share tokens
                         $.get(getApiUrl('scan') + '&dir=' + encodeURIComponent(path), function(data) {
                            if(!data.error) {
                                folder.loaded = true;
                                data.forEach(f => {
                                    if (f.type === 'folder') {
                                        const fId = getIdForPath(f.path);
                                        if (!allFolders.find(af => af.id === fId)) allFolders.push({ id: fId, name: f.name, parent: id, path: f.path, hasChildren: true, loaded: false });
                                    }
                                });
                                renderSidebarTree();
                            }
                         }, 'json').fail(function(jqXHR) {
                             // Handle error specifically for HTML response (auth redirect)
                             if (jqXHR.status === 200 && jqXHR.responseText.trim().startsWith('<')) {
                                 console.error("Received HTML instead of JSON. Session likely expired.");
                                 // Optional: reload to show login
                                 // window.location.reload(); 
                             }
                         });
                    } else renderSidebarTree();
                }
            }

            $('.sort-header').on('click', function() { 
                const key = $(this).data('sort'); 
                if (sortConfig.key === key) sortConfig.order = sortConfig.order === 'asc' ? 'desc' : 'asc'; 
                else { sortConfig.key = key; sortConfig.order = 'asc'; } 
                renderFiles(); 
            });

            $('#view-grid').click(() => { viewMode = 'grid'; updateViewToggleUI(); renderFiles(); });
            $('#view-list').click(() => { viewMode = 'list'; updateViewToggleUI(); renderFiles(); });
            $('#search-input').on('input', renderFiles);
            $(document).on('click', '.btn-more', function(e) { 
                e.stopPropagation(); 
                activeItemId = $(this).closest('.file-item').data('id'); 
                
                // --- Show/Hide Unzip Button Logic (only if upload allowed) ---
                if (perms.upload) {
                    const item = mockFiles.find(f => f.id === activeItemId);
                    if (item && item.extension === 'zip') {
                        $('[data-action="unzip"]').removeClass('hidden');
                    } else {
                        $('[data-action="unzip"]').addClass('hidden');
                    }
                }
                
                // --- NEW SHOW/HIDE LOGIC FOR OFFICE ---
                const item = mockFiles.find(f => f.id === activeItemId);
                const isOffice = ['doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx'].includes(item.extension);
                if (isOffice) $('#btn-open-onlyoffice').removeClass('hidden');
                else $('#btn-open-onlyoffice').addClass('hidden');
                
                const menu = $('#action-menu'); const winW = $(window).width(); const menuW = 200; 
                let left = e.pageX; let top = e.pageY; 
                if (left + menuW > winW) left = left - menuW; 
                if (top + 100 > $(window).height()) top = top - 100;
                menu.css({top: top, left: left}).fadeIn(100); 
            });
            $(document).click(() => $('#action-menu').fadeOut(100));
            $(document).on('click', '.breadcrumb-nav', function() {
                const id = $(this).data('id');
                loadFolder(id);
            });
            
            $(document).on('click', '.tree-node', function(e) {
                if ($(e.target).closest('.toggle-wrapper').length) return;
                const id = $(this).data('id');
                
                // Hauptinhalt laden
                loadFolder(id);
                
                // Baum umschalten (Toggle)
                if (id !== 0) {
                    toggleSidebarFolder(id);
                }
                
                if(window.innerWidth < 768) $('#sidebar').addClass('-translate-x-full');
            });
            
            $(document).on('keydown', function(e) {
                if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                    if (!$('#text-editor-modal').hasClass('hidden')) {
                        e.preventDefault();
                        saveCurrentFile();
                    }
                }
            });
            loadFolder(0);
        });
    </script>
</body>
</html>