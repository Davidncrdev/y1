<?php
// Configuración optimizada
set_time_limit(600); // 10 minutos máximo
ini_set('memory_limit', '1G');
ini_set('max_execution_time', 600);

// Verificar si yt-dlp está disponible
function checkDependencies() {
    $output = [];
    $returnCode = 0;
    exec('which yt-dlp', $output, $returnCode);
    return $returnCode === 0;
}

// Validar URL de YouTube
function isValidYouTubeUrl($url) {
    $pattern = '/^(https?:\/\/)?(www\.)?(youtube\.com\/(watch\?v=|embed\/|shorts\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/';
    return preg_match($pattern, $url);
}

// Sanitizar nombre de archivo
function sanitizeFilename($filename) {
    $filename = preg_replace('/[^a-zA-Z0-9_\-\s]/', '', $filename);
    $filename = preg_replace('/\s+/', '_', $filename);
    return substr($filename, 0, 80);
}

// Función para ejecutar comandos con timeout
function executeCommand($command, $timeout = 600) {
    $descriptorspec = [
        0 => ["pipe", "r"],  // stdin
        1 => ["pipe", "w"],  // stdout
        2 => ["pipe", "w"]   // stderr
    ];

    $process = proc_open($command, $descriptorspec, $pipes);
    
    if (!is_resource($process)) {
        throw new Exception("No se pudo ejecutar el comando");
    }

    // Configurar timeout
    $startTime = time();
    $output = '';
    $stderr = '';

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $status = proc_get_status($process);
    
    while ($status['running']) {
        // Leer stdout
        while ($chunk = fread($pipes[1], 8192)) {
            $output .= $chunk;
        }
        
        // Leer stderr
        while ($chunk = fread($pipes[2], 8192)) {
            $stderr .= $chunk;
        }
        
        // Verificar timeout
        if ((time() - $startTime) > $timeout) {
            proc_terminate($process);
            throw new Exception("Timeout: El proceso tardó demasiado tiempo");
        }
        
        usleep(100000); // 100ms
        $status = proc_get_status($process);
    }

    // Leer cualquier salida restante
    while ($chunk = fread($pipes[1], 8192)) {
        $output .= $chunk;
    }
    while ($chunk = fread($pipes[2], 8192)) {
        $stderr .= $chunk;
    }

    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    
    $returnCode = proc_close($process);

    return [
        'output' => $output,
        'stderr' => $stderr,
        'returnCode' => $returnCode
    ];
}

// Headers para JSON
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido']);
    exit;
}

// Verificar dependencias
if (!checkDependencies()) {
    http_response_code(500);
    echo json_encode(['error' => 'yt-dlp no está instalado en el servidor. Instala con: brew install yt-dlp']);
    exit;
}

// Obtener datos del formulario
$url = trim($_POST['url'] ?? '');
$quality = $_POST['quality'] ?? '720';

// Validar URL
if (empty($url) || !isValidYouTubeUrl($url)) {
    http_response_code(400);
    echo json_encode(['error' => 'URL de YouTube no válida']);
    exit;
}

// Directorio de descargas en el escritorio del usuario actual
$desktopDir = getenv('HOME') . '/Desktop/downloads';
$downloadDir = $desktopDir;
if (!is_dir($downloadDir)) {
    if (!mkdir($downloadDir, 0755, true)) {
        http_response_code(500);
        echo json_encode(['error' => 'No se pudo crear el directorio de descargas en el escritorio']);
        exit;
    }
}

// Configurar calidad optimizada
$qualityMap = [
    '720' => 'best[height<=720][ext=mp4]/best[height<=720]',
    '480' => 'best[height<=480][ext=mp4]/best[height<=480]',
    '360' => 'best[height<=360][ext=mp4]/best[height<=360]',
    '240' => 'best[height<=240][ext=mp4]/best[height<=240]',
    'best' => 'best[ext=mp4]/best'
];

$format = $qualityMap[$quality] ?? $qualityMap['720'];

try {
    // Obtener información del video (más rápido)
    $infoCommand = "yt-dlp --dump-json --no-warnings --no-playlist \"{$url}\"";
    $result = executeCommand($infoCommand, 30);
    
    if ($result['returnCode'] !== 0) {
        throw new Exception('No se pudo obtener información del video: ' . $result['stderr']);
    }
    
    $videoData = json_decode($result['output'], true);
    
    if (!$videoData || !isset($videoData['title'])) {
        throw new Exception('No se pudo obtener información del video');
    }
    
    $safeTitle = sanitizeFilename($videoData['title']);
    $outputFile = $downloadDir . '/' . $safeTitle;
    
    // Comando de descarga optimizado
    $downloadCommand = "yt-dlp " .
        "-f \"{$format}\" " .
        "-o \"{$outputFile}.%(ext)s\" " .
        "--no-warnings " .
        "--no-playlist " .
        "--merge-output-format mp4 " .
        "--throttled-rate 100K " .
        "\"{$url}\"";
    
    // Ejecutar descarga
    $downloadResult = executeCommand($downloadCommand, 540); // 9 minutos para descarga
    
    if ($downloadResult['returnCode'] !== 0) {
        // Intentar con formato alternativo si falla
        $fallbackCommand = "yt-dlp " .
            "-f \"best[height<=720]\" " .
            "-o \"{$outputFile}.%(ext)s\" " .
            "--no-warnings " .
            "--no-playlist " .
            "\"{$url}\"";
            
        $downloadResult = executeCommand($fallbackCommand, 540);
        
        if ($downloadResult['returnCode'] !== 0) {
            throw new Exception('Error en la descarga: ' . $downloadResult['stderr']);
        }
    }
    
    // Buscar el archivo descargado
    $downloadedFiles = glob($downloadDir . '/' . $safeTitle . '*.mp4');
    if (empty($downloadedFiles)) {
        // Buscar otros formatos
        $downloadedFiles = glob($downloadDir . '/' . $safeTitle . '*');
    }
    
    if (empty($downloadedFiles)) {
        throw new Exception('No se pudo encontrar el archivo descargado');
    }
    
    $downloadedFile = $downloadedFiles[0];
    $filename = basename($downloadedFile);
    
    // Verificar tamaño del archivo
    $fileSize = filesize($downloadedFile);
    if ($fileSize === false || $fileSize < 1024) {
        throw new Exception('El archivo descargado está vacío o corrupto');
    }
    
    echo json_encode([
        'success' => true,
        'filename' => $filename,
        'title' => $videoData['title'],
        'filesize' => $fileSize,
        'download_url' => 'downloads/' . urlencode($filename)
    ]);
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>