<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

// 1. Konfigurasi Filebase
$accessKey = 'C209A801E44CBA06B8A1';
$secretKey = 'kpaRuEjNlkhrhjXVAQ0OFzxUcKBN5MjJxG8nbP2S';
$bucket    = 'coba-filebase';
$region    = 'auto';
$endpoint  = 'https://s3.filebase.io';
$host      = parse_url($endpoint, PHP_URL_HOST);

$message   = '';
$objectKey = '';
$fileMime  = '';

// 2. Proses Upload saat form disubmit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['media'])) {
    if ($_FILES['media']['error'] === UPLOAD_ERR_OK) {
        $tmpFile  = $_FILES['media']['tmp_name'];
        $mimeType = (string) (mime_content_type($tmpFile) ?: 'application/octet-stream');
        $fileSize = filesize($tmpFile);

        if ($fileSize > 10 * 1024 * 1024) {
            $message = 'Ukuran file maksimal 10 MB.';
        } elseif (!$host) {
            $message = 'Endpoint Filebase tidak valid.';
        } else {
            $cleanName   = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($_FILES['media']['name']));
            $keyCandidate = 'multimedia/' . time() . '_' . ($cleanName ?: 'file.bin');
            $payloadHash  = hash_file('sha256', $tmpFile);

            $amzDate   = gmdate('Ymd\THis\Z');
            $shortDate = gmdate('Ymd');

            $canonicalUri = '/' . rawurlencode($bucket) . '/' . str_replace('%2F', '/', rawurlencode($keyCandidate));

            $canonicalHeaders =
                "content-type:{$mimeType}\n" .
                "host:{$host}\n" .
                "x-amz-content-sha256:{$payloadHash}\n" .
                "x-amz-date:{$amzDate}\n";

            $signedHeaders = 'content-type;host;x-amz-content-sha256;x-amz-date';

            $canonicalRequest = implode("\n", [
                'PUT',
                $canonicalUri,
                '',
                $canonicalHeaders,
                $signedHeaders,
                $payloadHash
            ]);

            $credentialScope = "{$shortDate}/{$region}/s3/aws4_request";
            $stringToSign    = implode("\n", [
                'AWS4-HMAC-SHA256',
                $amzDate,
                $credentialScope,
                hash('sha256', $canonicalRequest)
            ]);

            $kDate     = hash_hmac('sha256', $shortDate, 'AWS4' . $secretKey, true);
            $kRegion   = hash_hmac('sha256', $region, $kDate, true);
            $kService  = hash_hmac('sha256', 's3', $kRegion, true);
            $kSigning  = hash_hmac('sha256', 'aws4_request', $kService, true);
            $signature = hash_hmac('sha256', $stringToSign, $kSigning);

            $authorization = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

            $url = "https://{$host}{$canonicalUri}";
            $fp  = fopen($tmpFile, 'rb');

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST  => 'PUT',
                CURLOPT_INFILE         => $fp,
                CURLOPT_INFILESIZE     => $fileSize,
                CURLOPT_UPLOAD         => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER         => true,
                CURLOPT_HTTPHEADER     => [
                    "Authorization: {$authorization}",
                    "Content-Type: {$mimeType}",
                    "x-amz-content-sha256: {$payloadHash}",
                    "x-amz-date: {$amzDate}",
                ],
            ]);

            $response  = curl_exec($ch);
            $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $headerLen = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            curl_close($ch);
            fclose($fp);

            if ($curlError) {
                $message = 'Error cURL: ' . $curlError;
            } elseif ($httpCode >= 200 && $httpCode < 300) {
                $objectKey = $keyCandidate;
                $fileMime  = $mimeType;
                $message   = "Berhasil diunggah ke bucket private Filebase (HTTP {$httpCode}).";
            } else {
                $body    = trim(substr((string) $response, $headerLen));
                $message = "Gagal upload (HTTP {$httpCode}): " . ($body ?: 'Tidak ada body respons');
            }
        }
    } else {
        $message = 'Pilih file terlebih dahulu.';
    }
}

$mimeSafe   = (string) $fileMime;
$previewUrl = $objectKey !== ''
    ? 'preview.php?key=' . rawurlencode($objectKey) . '&mime=' . rawurlencode($mimeSafe)
    : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Praktikum Multimedia - Bucket Private Filebase</title>
</head>
<body>
    <h2>Upload Aset Multimedia ke Filebase (Bucket Private)</h2>

    <?php if ($message): ?>
        <p><strong><?= htmlspecialchars($message) ?></strong></p>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <input type="file" name="media" accept="image/*,audio/*,video/*" required>
        <button type="submit">Upload</button>
    </form>

    <?php if ($previewUrl !== ''): ?>
        <h3>Preview Hasil Upload</h3>
        <p>Key Objek: <code><?= htmlspecialchars($objectKey) ?></code></p>
        <p><a href="<?= htmlspecialchars($previewUrl) ?>" target="_blank">Buka Stream Preview</a></p>

        <?php if (str_starts_with($mimeSafe, 'image/')): ?>
            <img src="<?= htmlspecialchars($previewUrl) ?>" alt="Preview Gambar" style="max-width:360px; display:block; margin-top:10px;">
        <?php elseif (str_starts_with($mimeSafe, 'audio/')): ?>
            <audio controls style="margin-top:10px;">
                <source src="<?= htmlspecialchars($previewUrl) ?>" type="<?= htmlspecialchars($mimeSafe) ?>">
                Browser tidak mendukung pemutar audio.
            </audio>
        <?php elseif (str_starts_with($mimeSafe, 'video/')): ?>
            <video controls style="max-width:480px; display:block; margin-top:10px;">
                <source src="<?= htmlspecialchars($previewUrl) ?>" type="<?= htmlspecialchars($mimeSafe) ?>">
                Browser tidak mendukung pemutar video.
            </video>
        <?php else: ?>
            <p>File terunggah (tipe: <code><?= htmlspecialchars($mimeSafe) ?></code>).</p>
        <?php endif; ?>
    <?php endif; ?>
</body>
</html>