<?php
require __DIR__ . '/vendor/autoload.php';

// Configuration
$botToken = getenv('BOT_TOKEN') ?: 'YOUR_BOT_TOKEN_HERE';
$apiUrl = 'https://api.telegram.org/bot' . $botToken . '/';
$downloadsDir = __DIR__ . '/downloads/';
$maxFileSize = 50 * 1024 * 1024; // 50MB
$adminUserId = getenv('ADMIN_USER_ID') ?: 'YOUR_ADMIN_ID'; // For error reporting
$maxExecutionTime = 300; // 5 minutes

// Supported domains
$supportedDomains = [
    'youtube.com',
    'youtu.be',
    'tiktok.com',
    'instagram.com',
    'twitter.com',
    'x.com',
    'facebook.com',
    'fb.watch',
    'dailymotion.com',
    'vimeo.com',
    'twitch.tv',
    'soundcloud.com'
];

// Create downloads directory
if (!file_exists($downloadsDir)) {
    mkdir($downloadsDir, 0777, true);
}

// Increase script timeout
set_time_limit($maxExecutionTime);

// Handle webhook request
$content = file_get_contents("php://input");
$update = json_decode($content, true);

if ($update) {
    processUpdate($update);
} else {
    // Web interface for setup and monitoring
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['setwebhook'])) {
            $webhookUrl = "https://" . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME'];
            $result = file_get_contents($apiUrl . "setWebhook?url=" . urlencode($webhookUrl));
            
            header('Content-Type: application/json');
            echo json_encode([
                'status' => 'success',
                'message' => 'Webhook set successfully',
                'result' => json_decode($result, true)
            ], JSON_PRETTY_PRINT);
        } else {
            echo "<h1>Easy Downloader Bot</h1>";
            echo "<p>This bot is running successfully!</p>";
            echo "<p>To set up the webhook, visit: <a href='?setwebhook=1'>" . $_SERVER['SCRIPT_NAME'] . "?setwebhook=1</a></p>";
            echo "<p>Current time: " . date('Y-m-d H:i:s') . "</p>";
            echo "<p>Disk space: " . round(disk_free_space(__DIR__) / (1024 * 1024), 2) . "MB free</p>";
        }
    } else {
        http_response_code(400);
        echo "Invalid request";
    }
}

/**
 * Process Telegram update
 */
function processUpdate($update) {
    global $apiUrl, $supportedDomains, $downloadsDir, $maxFileSize, $adminUserId;
    
    if (isset($update['message'])) {
        $message = $update['message'];
        $chatId = $message['chat']['id'];
        $text = trim($message['text'] ?? '');
        $messageId = $message['message_id'];
        
        // Handle commands
        if (strpos($text, '/start') === 0) {
            sendMessage($chatId, "📥 Welcome to Easy Downloader Bot!\n\nJust send me a link from:\n- YouTube\n- TikTok\n- Instagram\n- Twitter\n- Facebook\n\nI'll download it and send it back to you!");
            return;
        }
        
        if (strpos($text, '/help') === 0) {
            sendMessage($chatId, "❓ How to use:\n\n1. Send any supported link\n2. I'll download the file\n3. Receive it in chat\n\n✅ Supported services:\n- YouTube\n- TikTok\n- Instagram\n- Twitter\n- Facebook\n- DailyMotion\n- Vimeo\n- Twitch\n- SoundCloud\n\n⚠️ Note: Files over 50MB will be compressed");
            return;
        }
        
        // Handle URLs
        if (filter_var($text, FILTER_VALIDATE_URL)) {
            $domain = parse_url($text, PHP_URL_HOST);
            $isSupported = false;
            
            // Remove www. prefix for matching
            $cleanDomain = str_replace('www.', '', $domain);
            
            foreach ($supportedDomains as $d) {
                if (strpos($cleanDomain, $d) !== false) {
                    $isSupported = true;
                    break;
                }
            }
            
            if ($isSupported) {
                // Send initial confirmation
                sendMessage($chatId, "🔍 Processing your link: " . parse_url($text, PHP_URL_HOST) . "\n⏳ Downloading...");
                
                // Process download in background to avoid timeout
                execInBackground($chatId, $messageId, $text);
            } else {
                sendMessage($chatId, "⚠️ Unsupported domain. I support:\n" . implode("\n", array_map(function($d) {
                    return "- " . ucfirst($d);
                }, $supportedDomains)));
            }
        } else {
            sendMessage($chatId, "❌ Please send a valid URL or use /help for instructions.");
        }
    }
}

/**
 * Execute download in background
 */
function execInBackground($chatId, $messageId, $url) {
    // Generate a unique process ID
    $processId = uniqid();
    
    // Save task to temporary file
    $taskData = [
        'chat_id' => $chatId,
        'message_id' => $messageId,
        'url' => $url,
        'started_at' => time()
    ];
    
    file_put_contents(__DIR__ . "/task_$processId.json", json_encode($taskData));
    
    // Build command to run in background
    $scriptPath = __DIR__ . '/index.php';
    $command = "php \"$scriptPath\" process_download $processId > /dev/null 2>&1 &";
    
    // Execute command
    shell_exec($command);
}

/**
 * Handle download process
 */
if (isset($argv[1]) && $argv[1] === 'process_download' && isset($argv[2])) {
    $processId = $argv[2];
    $taskFile = __DIR__ . "/task_$processId.json";
    
    if (file_exists($taskFile)) {
        $taskData = json_decode(file_get_contents($taskFile), true);
        $chatId = $taskData['chat_id'];
        $url = $taskData['url'];
        
        try {
            downloadAndSendMedia($chatId, $url);
            unlink($taskFile);
        } catch (Exception $e) {
            sendMessage($chatId, "❌ Error: " . $e->getMessage());
            error_log("Download failed: " . $e->getMessage());
            unlink($taskFile);
        }
    }
    exit;
}

/**
 * Download and send media
 */
function downloadAndSendMedia($chatId, $url) {
    global $apiUrl, $downloadsDir, $maxFileSize, $adminUserId;
    
    try {
        // Show downloading status
        sendAction($chatId, 'upload_video');
        
        // Generate unique filename
        $filename = uniqid('dl_') . '.mp4';
        $filepath = $downloadsDir . $filename;
        
        // Download using yt-dlp
        $command = "yt-dlp -f 'bestvideo[ext=mp4]+bestaudio[ext=m4a]/best[ext=mp4]/best' -o " . 
                   escapeshellarg($filepath) . " " . escapeshellarg($url);
        
        exec($command, $output, $returnCode);
        
        if ($returnCode !== 0 || !file_exists($filepath)) {
            throw new Exception("Download failed for URL: $url");
        }
        
        // Check file size
        $fileSize = filesize($filepath);
        $compressed = false;
        $compressionDetails = '';
        
        // Compress if too large
        if ($fileSize > $maxFileSize) {
            sendMessage($chatId, "📦 File is large (" . formatBytes($fileSize) . "), compressing...");
            
            $compressedPath = compressVideo($filepath);
            
            if ($compressedPath && file_exists($compressedPath)) {
                unlink($filepath);
                $filepath = $compressedPath;
                $compressed = true;
                $compressionDetails = "\n🔧 Compressed to " . formatBytes(filesize($filepath));
            }
        }
        
        // Check if file still exists
        if (!file_exists($filepath)) {
            throw new Exception("File lost after compression");
        }
        
        // Get video duration
        $duration = @shell_exec("ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 " . escapeshellarg($filepath));
        $duration = $duration ? round($duration) : 0;
        
        // Show uploading status
        sendAction($chatId, 'upload_video');
        
        // Send file to user
        $caption = "✅ Download complete!\n" . 
                   "📦 Size: " . formatBytes(filesize($filepath)) . $compressionDetails . "\n" .
                   "⏱ Duration: " . ($duration > 0 ? gmdate("i:s", $duration) . " min" : "N/A");
        
        if (filesize($filepath) > 50 * 1024 * 1024) {
            // For very large files, send as document
            sendDocument($chatId, $filepath, $caption);
        } else {
            // For smaller files, send as video
            sendVideo($chatId, $filepath, $caption, $duration);
        }
        
        // Clean up
        if (file_exists($filepath)) {
            unlink($filepath);
        }
        
    } catch (Exception $e) {
        // Notify user
        sendMessage($chatId, "❌ Sorry, I couldn't download that. Please try another link.");
        
        // Notify admin
        if ($adminUserId) {
            sendMessage($adminUserId, "⚠️ Download failed:\nURL: $url\nError: " . $e->getMessage());
        }
        
        error_log("Download error: " . $e->getMessage());
    }
}

/**
 * Compress video file
 */
function compressVideo($inputPath) {
    $outputPath = $inputPath . '_compressed.mp4';
    
    $command = "ffmpeg -i " . escapeshellarg($inputPath) . 
               " -vcodec libx264 -crf 28 -preset medium -vf 'scale=trunc(iw/2)*2:trunc(ih/2)*2' " .
               escapeshellarg($outputPath) . " 2>&1";
    
    exec($command, $output, $returnCode);
    
    return ($returnCode === 0 && file_exists($outputPath)) ? $outputPath : false;
}

/**
 * Format bytes to human-readable format
 */
function formatBytes($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}

/**
 * Telegram API functions
 */
function sendMessage($chatId, $text) {
    global $apiUrl;
    
    $data = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML'
    ];
    
    file_get_contents($apiUrl . "sendMessage?" . http_build_query($data));
}

function sendAction($chatId, $action) {
    global $apiUrl;
    
    $data = [
        'chat_id' => $chatId,
        'action' => $action
    ];
    
    file_get_contents($apiUrl . "sendChatAction?" . http_build_query($data));
}

function sendVideo($chatId, $filepath, $caption = '', $duration = 0) {
    global $apiUrl;
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $apiUrl . "sendVideo");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    
    $postFields = [
        'chat_id' => $chatId,
        'caption' => $caption,
        'video' => new CURLFile($filepath),
        'supports_streaming' => true,
        'duration' => $duration
    ];
    
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    $response = curl_exec($ch);
    
    if (curl_errno($ch)) {
        error_log("cURL error: " . curl_error($ch));
    }
    
    curl_close($ch);
    
    return $response;
}

function sendDocument($chatId, $filepath, $caption = '') {
    global $apiUrl;
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $apiUrl . "sendDocument");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    
    $postFields = [
        'chat_id' => $chatId,
        'caption' => $caption,
        'document' => new CURLFile($filepath)
    ];
    
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    $response = curl_exec($ch);
    
    if (curl_errno($ch)) {
        error_log("cURL error: " . curl_error($ch));
    }
    
    curl_close($ch);
    
    return $response;
}