<?php
declare(strict_types=1);

namespace App;

/**
 * Thin HTTP client for the Python face-service.
 */
final class FaceClient
{
    public function __construct(private string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * Send raw image bytes to the face-service and get back the embedding.
     *
     * @return array{found:bool,count:int,embedding?:float[],bbox?:float[],det_score?:float}
     */
    public function embed(string $imageBytes, string $filename = 'face.jpg'): array
    {
        $url = $this->baseUrl . '/embed';
        $boundary = '----devin' . bin2hex(random_bytes(8));

        $body  = "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n";
        $body .= "Content-Type: application/octet-stream\r\n\r\n";
        $body .= $imageBytes . "\r\n";
        $body .= "--{$boundary}--\r\n";

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                "Content-Type: multipart/form-data; boundary={$boundary}",
            ],
            CURLOPT_TIMEOUT        => 30,
        ]);

        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("face-service request failed: {$err}");
        }
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode((string) $resp, true);
        if ($code >= 400 || !is_array($data)) {
            $detail = is_array($data) && isset($data['detail']) ? $data['detail'] : (string) $resp;
            throw new \RuntimeException("face-service error ({$code}): {$detail}");
        }
        return $data;
    }
}
