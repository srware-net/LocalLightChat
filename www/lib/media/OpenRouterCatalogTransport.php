<?php
declare(strict_types=1);

// Catalog reads are safe to retry; generation submissions must never be retried here.
function llc_or_catalog_redact(string $message, string $key): string {
  if ($key !== '') $message = str_replace($key, '[redacted]', $message);
  return substr(preg_replace('/sk-or-[A-Za-z0-9_-]+/i', '[redacted]', $message) ?? '', 0, 400);
}
function llc_or_catalog_decode(string $raw, int $status, string $type, string $path, string $key): array {
  $label = 'OpenRouter ' . $path . ' (HTTP ' . $status . ', ' . ($type ?: 'no Content-Type') . ', ' . strlen($raw) . ' bytes)';
  $j = json_decode(ltrim($raw, "\xEF\xBB\xBF"), true);
  if (is_array($j) && isset($j['error'])) {
    $error = $j['error'];
    $message = is_array($error) ? ($error['message'] ?? 'API error') : $error;
    throw new RuntimeException($label . ': ' . llc_or_catalog_redact(is_string($message) ? $message : 'API error', $key), $status);
  }
  if ($status < 200 || $status >= 300) throw new RuntimeException($label . ': HTTP request failed.', $status);
  if (!is_array($j)) throw new RuntimeException($label . ': invalid JSON (' . json_last_error_msg() . ').', $status);
  if (!is_array($j['data'] ?? null) || !array_is_list($j['data'])) {
    // Never print raw response bodies: they may contain credentials or private data.
    $keys = array_intersect(array_keys($j), ['data','models','error','message','status','object','code','success','result']);
    throw new RuntimeException($label . ': expected a data array; recognized response fields: ' . (implode(', ', $keys) ?: 'none') . '.', $status);
  }
  return $j;
}
function llc_or_catalog_request(string $url, string $key, string $path, bool $bust = false): array {
  if ($bust) $url .= (str_contains($url,'?') ? '&' : '?') . '_pwc_catalog=' . bin2hex(random_bytes(6));
  $headers = ['Accept: application/json', 'Cache-Control: no-cache', 'Pragma: no-cache', 'X-OpenRouter-Title: PrivateWebChat'];
  if ($key !== '' && $key !== '********') $headers[] = 'Authorization: Bearer ' . $key;
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_HTTPGET=>true, CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true,
    CURLOPT_ENCODING=>'', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>25,
    CURLOPT_USERAGENT=>'PrivateWebChat/1.0']);
  try { $raw=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $type=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE); $err=curl_error($ch); }
  finally { curl_close($ch); }
  if (!is_string($raw)) throw new RuntimeException('OpenRouter ' . $path . ' transport error: ' . llc_or_catalog_redact($err, $key));
  return llc_or_catalog_decode($raw,$status,$type,$path,$key);
}
function llc_or_catalog_load(string $url, string $key, string $path, ?callable $request = null): array {
  $request = $request ?? 'llc_or_catalog_request';
  $j = $request($url,$key,$path,false);
  if ($j['data'] === []) {
    // An empty successful edge/CDN response is not a valid replacement for a catalog.
    $j = $request($url,$key,$path,true);
    if ($j['data'] === []) throw new RuntimeException('OpenRouter ' . $path . ' returned HTTP 200 with zero upstream models twice (including a cache-bypassing retry).');
  }
  return $j;
}
