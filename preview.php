<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

$accessKey = 'C209A801E44CBA06B8A1';
$secretKey = 'kpaRuEjNlkhrhjXVAQ0OFzxUcKBN5MjJxG8nbP2S';
$bucket    = 'coba-filebase';
$region    = 'auto';
$endpoint  = 'https://s3.filebase.io';
$host      = parse_url($endpoint, PHP_URL_HOST);

$objectKey = $_GET['key'] ?? '';
$mimeType  = $_GET['mime'] ?? 'application/octet-stream';

// Cegah path traversal sederhana
if ($objectKey === '' || str_contains($objectKey, '..') || !$host) {
    http_response_code(400);
    exit('Key objek tidak valid.');
}

// Untuk GET Object tanpa payload body, SHA256 payload kosong
$payloadHash = hash('sha256', '');
$amzDate     = gmdate('Ymd\THis\Z');
$shortDate   = gmdate('Ymd');

$canonicalUri = '/' . rawurlencode($bucket) . '/' . str_replace('%2F', '/', rawurlencode($objectKey));

$canonicalHeaders =
    "host:{$host}\n" .
    "x-amz-content-sha256:{$payloadHash}\n" .
    "x-amz-date:{$amzDate}\n";

$signedHeaders = 'host;x-amz-content-sha256;x-amz-date';

$canonicalRequest = implode("\n", [
    'GET',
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

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_HTTPGET        => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER         => true,
    CURLOPT_HTTPHEADER     => [
        "Authorization: {$authorization}",
        "x-amz-content-sha256: {$payloadHash}",
        "x-amz-date: {$amzDate}",
    ],
]);

$response  = curl_exec($ch);
$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
$headerLen = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
curl_close($ch);

if ($curlError) {
    http_response_code(502);
    exit('Error cURL: ' . $curlError);
}

$body = substr((string) $response, $headerLen);

if ($httpCode < 200 || $httpCode >= 300) {
    http_response_code($httpCode ?: 500);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Gagal mengambil objek (HTTP {$httpCode}):\n" . trim($body));
}

// Bersihkan tipe MIME agar aman dipakai di header
$safeMime = preg_replace('/[^a-zA-Z0-9\/+.-]/', '', $mimeType) ?: 'application/octet-stream';

header('Content-Type: ' . $safeMime);
header('Content-Length: ' . strlen($body));
echo $body;