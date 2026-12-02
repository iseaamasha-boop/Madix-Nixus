<?php
declare(strict_types=1);

namespace Guard\Core;

final class CurlHttp implements Http
{
    public function request(string $method, string $url, array $headers = [], string|array|null $body = null, int $timeout = 15): HttpResponse
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return new HttpResponse(0, '', 'curl_init failed');
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'MADIX-Guard/' . GUARD_VERSION,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $out === false ? (curl_error($ch) ?: 'request failed') : '';
        curl_close($ch);
        return new HttpResponse($status, is_string($out) ? $out : '', $error);
    }
}
