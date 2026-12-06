<?php
declare(strict_types=1);

/**
 * OpenAI-compatible LLM provider (including OpenRouter and llama.cpp).
 *
 * This file owns /models discovery, Chat Completions stream processing,
 * tool-call delta normalization and provider-specific response handling.
 * Application-level chat/agent orchestration and generic SSE delivery
 * remain in api.php. Existing llc_* function names are intentionally kept
 * to avoid changing callers during this extraction.
 */
/**
 * OpenRouter exposes provider-neutral reasoning controls through
 * reasoning: { effort: ... }, while OpenAI-compatible Chat Completions
 * commonly use the OpenAI-style reasoning_effort field. Keep one per-chat
 * UI parameter and translate only for a positively identified OpenRouter
 * connection. Unsupported models are unaffected unless the user explicitly
 * enables the override.
 */
function llc_connection_is_openrouter(array $conn): bool {
  $base = trim((string)($conn['base_url'] ?? ''));
  if ($base === '') return false;
  $host = strtolower((string)(parse_url($base, PHP_URL_HOST) ?? ''));
  if ($host === '') return false;
  return $host === 'openrouter.ai' || str_ends_with($host, '.openrouter.ai');
}

function llc_apply_reasoning_effort_param(array $params, array $conn): array {
  if (!array_key_exists('reasoning_effort', $params)) return $params;

  $effort = strtolower(trim((string)$params['reasoning_effort']));
  unset($params['reasoning_effort']);

  // Union of currently used OpenAI/OpenRouter effort names. Individual models
  // may support only a subset; in that case the upstream API should report it.
  if (!in_array($effort, ['none','minimal','low','medium','high','xhigh','max'], true)) {
    return $params;
  }

  if (llc_connection_is_openrouter($conn)) {
    $reasoning = is_array($params['reasoning'] ?? null) ? $params['reasoning'] : [];
    $reasoning['effort'] = $effort;
    $params['reasoning'] = $reasoning;
    return $params;
  }

  $params['reasoning_effort'] = $effort;
  return $params;
}

/**
 * Service-tier overrides are supported by OpenRouter and the official OpenAI
 * Chat Completions API. The latter does not document ultrafast (Responses only).
 * Ignore unsupported connections/values; normalize aliases before forwarding.
 */
function llc_apply_service_tier_param(array $params, array $conn): array {
  if (!array_key_exists('service_tier', $params)) return $params;
  $raw = $params['service_tier'];
  unset($params['service_tier']);
  if (!is_string($raw)) return $params;
  if (($conn['connection_type'] ?? 'openai_compatible') !== 'openai_compatible') return $params;

  $host = strtolower((string)parse_url(trim((string)($conn['base_url'] ?? '')), PHP_URL_HOST));
  if (llc_connection_is_openrouter($conn)) {
    $allowed = ['default','flex','priority','ultrafast'];
  } elseif ($host === 'api.openai.com') {
    $allowed = ['auto','default','flex','scale','priority'];
  } else {
    return $params;
  }
  $tier = strtolower(trim($raw));
  if ($tier === 'fast') $tier = 'priority';
  if (in_array($tier, $allowed, true)) {
    $params['service_tier'] = $tier;
  }
  return $params;
}

/**
 * Stream an OpenAI-compatible chat/completions SSE response to the client as our own SSE events.
 * Expects caller already set Content-Type: text/event-stream etc.
 */
function llc_stream_upstream_sse(string $url, array $hdrs, array $payload): void {
  // Split inline <think>...</think> blocks out of normal content during streaming.
  $inThink = false;
  $thinkCarry = '';

  $ended = false;
  $lastPingAt = microtime(true);
  $lastUpstreamAt = microtime(true);

  $statsSent = false;

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => $hdrs,
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_HEADER => false,
    CURLOPT_TIMEOUT => 0,
    CURLOPT_CONNECTTIMEOUT => 20,
  ]);

  $buf = '';
  curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) use (&$buf, &$inThink, &$thinkCarry, &$ended, &$lastUpstreamAt, &$statsSent) {
    if (connection_aborted()) return 0;
    $lastUpstreamAt = microtime(true);
    $buf .= $data;
    while (true) {
      $pos = strpos($buf, "\n");
      if ($pos === false) break;
      $line = trim(substr($buf, 0, $pos));
      $buf = substr($buf, $pos + 1);

      if ($line === '' || !str_starts_with($line, 'data:')) continue;
      $payload = trim(substr($line, 5));
      if ($payload === '[DONE]') {
        if ($thinkCarry !== '') {
          llc_sse_send(['type'=>($inThink?'reasoning':'content'),'delta'=>$thinkCarry]);
          $thinkCarry = '';
        }
        if (!$ended) {
          $ended = true;
          llc_sse_send(['type'=>'done']);
        }
        continue;
      }

      $j = json_decode($payload, true);
      if (!is_array($j)) continue;

      if (!$statsSent) {
        $stats = llc_extract_upstream_speed_stats($j);
        if (is_array($stats)) {
          $statsSent = true;
          llc_sse_send($stats);
        }
      }

      $choice0 = $j['choices'][0] ?? null;
      $delta = (is_array($choice0) ? ($choice0['delta'] ?? null) : null);
      $msg = (is_array($choice0) ? ($choice0['message'] ?? null) : null);
      if (!is_array($msg)) $msg = ($j['message'] ?? null);

      // Out-of-band reasoning fields (preferred)
      if (is_array($delta)) {
        foreach (['reasoning','reasoning_content'] as $rk) {
          if (isset($delta[$rk]) && is_string($delta[$rk]) && $delta[$rk] !== '') {
            llc_sse_send(['type'=>'reasoning','delta'=>$delta[$rk]]);
          }
        }
      }
      if (is_array($msg)) {
        foreach (['reasoning','reasoning_content'] as $rk) {
          if (isset($msg[$rk]) && is_string($msg[$rk]) && $msg[$rk] !== '') {
            llc_sse_send(['type'=>'reasoning','delta'=>$msg[$rk]]);
          }
        }
      }

      // In-band content may contain <think>...</think>
      $contentChunk = null;
      if (is_array($delta) && isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
        $contentChunk = $delta['content'];
      } elseif (is_array($msg) && isset($msg['content']) && is_string($msg['content']) && $msg['content'] !== '') {
        $contentChunk = $msg['content'];
      }
      if (is_string($contentChunk) && $contentChunk !== '') {
        $parts = llc_split_think_stream($contentChunk, $inThink, $thinkCarry);
        if ($parts['reasoning'] !== '') llc_sse_send(['type'=>'reasoning','delta'=>$parts['reasoning']]);
        if ($parts['content'] !== '') llc_sse_send(['type'=>'content','delta'=>$parts['content']]);
      }
    }
    @ob_flush(); @flush();
    return strlen($data);
  });

  $mh = curl_multi_init();
  curl_multi_add_handle($mh, $ch);

  $active = null;
  do {
    do {
      $mrc = curl_multi_exec($mh, $active);
    } while ($mrc === CURLM_CALL_MULTI_PERFORM);

    $now = microtime(true);
    if (($now - $lastPingAt) >= 15.0) {
      llc_sse_send(['type'=>'ping']);
      $lastPingAt = $now;
    }

    if (connection_aborted()) {
      break;
    }

    if ($active) {
      curl_multi_select($mh, 1.0);
    }
  } while ($active && $mrc === CURLM_OK);

  $curlErr = curl_error($ch);
  $curlErrNo = curl_errno($ch);
  $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

  curl_multi_remove_handle($mh, $ch);
  curl_multi_close($mh);
  curl_close($ch);

  llc_dbg_log('stream_end', ['http'=>$httpCode,'curl_errno'=>$curlErrNo,'ended'=>$ended]);
  if (connection_aborted()) exit;

  if ($curlErrNo !== 0) llc_sse_error('Upstream error: ' . ($curlErr ?: ('cURL errno ' . $curlErrNo)));
  if ($httpCode !== 0 && ($httpCode < 200 || $httpCode >= 300)) llc_sse_error('Upstream HTTP ' . $httpCode);

  if ($thinkCarry !== '') {
    llc_sse_send(['type'=>($inThink?'reasoning':'content'),'delta'=>$thinkCarry]);
    $thinkCarry = '';
  }
  if (!$ended) llc_sse_send(['type'=>'done']);
  exit;
}

function llc_model_input_modalities_from_metadata(array $model): ?array {
  $candidates = [];
  if (is_array($model['architecture'] ?? null) && array_key_exists('input_modalities', $model['architecture'])) {
    $candidates[] = $model['architecture']['input_modalities'];
  }
  if (array_key_exists('input_modalities', $model)) $candidates[] = $model['input_modalities'];
  if (is_array($model['modalities'] ?? null) && array_key_exists('input', $model['modalities'])) {
    $candidates[] = $model['modalities']['input'];
  }
  foreach ($candidates as $candidate) {
    if (!is_array($candidate)) continue;
    $out = [];
    foreach ($candidate as $v) {
      $m = strtolower(trim((string)$v));
      if ($m !== '') $out[$m] = true;
    }
    if ($out) return array_keys($out);
  }
  return null;
}

function llc_model_capabilities_from_metadata(array $model, string $source = 'models'): array {
  $mods = llc_model_input_modalities_from_metadata($model);
  if (is_array($mods)) {
    return [
      'input_modalities'=>$mods,
      'image'=>in_array('image', $mods, true),
      'source'=>$source,
    ];
  }
  $modalities = is_array($model['modalities'] ?? null) ? $model['modalities'] : [];
  if (array_key_exists('vision', $modalities) && is_bool($modalities['vision'])) {
    return [
      'input_modalities'=>$modalities['vision'] ? ['text','image'] : ['text'],
      'image'=>(bool)$modalities['vision'],
      'source'=>$source,
    ];
  }
  return ['input_modalities'=>[], 'image'=>null, 'source'=>'unknown'];
}

function llc_model_image_error_looks_unsupported(string $message): bool {
  $m = strtolower($message);
  foreach ([
    'image input is not supported', 'image input not supported', 'image inputs are not supported',
    'image inputs not supported', 'images are not supported', 'vision is not supported',
    'vision not supported', 'does not support vision', 'multimodal is not supported',
    'multimodal not supported', 'does not support multimodal', 'image_url is not supported',
    'image_url not supported', 'image_url is only supported', 'image_url only supported',
    'only text input', 'only text inputs', 'unsupported content type: image',
    'invalid content type: image', 'unsupported image content', 'does not support image',
    'does not support images', 'no endpoints found that support image input',
    'no endpoint found that supports image input', 'no endpoints support image input'
  ] as $needle) {
    if (str_contains($m, $needle)) return true;
  }
  return false;
}

/**
 * Some OpenAI-compatible backends validate the model-generated function
 * arguments themselves and abort the whole HTTP request when the model emits
 * malformed JSON. That is a model-output error, not a fatal transport error:
 * the agent loop can give the failure back to the model and let it retry.
 */
function llc_model_tool_argument_error_looks_recoverable(string $message): bool {
  $m = strtolower($message);

  foreach ([
    'failed to parse tool call arguments as json',
    'failed to parse tool arguments as json',
    'invalid json tool arguments',
    'invalid tool call arguments json',
    'malformed json tool arguments',
  ] as $needle) {
    if (str_contains($m, $needle)) return true;
  }

  $mentionsToolCall = str_contains($m, 'tool call') || str_contains($m, 'tool_call') || str_contains($m, 'function call');
  $mentionsArguments = str_contains($m, 'argument');
  $mentionsJson = str_contains($m, 'json');
  $mentionsParseFailure = str_contains($m, 'parse error') || str_contains($m, 'failed to parse') ||
    str_contains($m, 'syntax error') || str_contains($m, 'invalid json') || str_contains($m, 'invalid literal');

  return $mentionsToolCall && $mentionsArguments && $mentionsJson && $mentionsParseFailure;
}

function llc_model_probe_llamacpp_models(string $base, array $headers, string $modelId): ?array {
  static $cache = [];
  $root = llc_llamacpp_native_root($base);
  if ($root === '') return null;
  $cacheKey = $root . '|' . hash('sha256', implode("\n", $headers));
  if (!array_key_exists($cacheKey, $cache)) {
    $cache[$cacheKey] = [];
    $ch = curl_init($root . '/models');
    curl_setopt_array($ch, [
      CURLOPT_HTTPGET=>true, CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true,
      CURLOPT_CONNECTTIMEOUT=>1, CURLOPT_TIMEOUT=>3,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (is_string($resp) && $code >= 200 && $code < 300) {
      $j = json_decode($resp, true);
      if (is_array($j)) {
        $items = is_array($j['models'] ?? null) ? $j['models'] : (is_array($j['data'] ?? null) ? $j['data'] : []);
        foreach ($items as $item) {
          if (!is_array($item)) continue;
          $id = (string)($item['id'] ?? $item['model'] ?? $item['name'] ?? '');
          if ($id === '') continue;
          $cap = llc_model_capabilities_from_metadata($item, 'llama.cpp:/models');
          if ($cap['image'] !== null) $cache[$cacheKey][$id] = $cap;
        }
      }
    }
  }
  return is_array($cache[$cacheKey][$modelId] ?? null) ? $cache[$cacheKey][$modelId] : null;
}

function llc_model_probe_llamacpp_props_json(string $base, array $headers, string $modelId): ?array {
  static $cache = [];
  $root = llc_llamacpp_native_root($base);
  if ($root === '') return null;
  $cacheKey = $root . '|' . hash('sha256', implode("\n", $headers)) . '|' . $modelId;
  if (array_key_exists($cacheKey, $cache)) return is_array($cache[$cacheKey]) ? $cache[$cacheKey] : null;

  $url = $root . '/props?model=' . rawurlencode($modelId) . '&autoload=false';
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_HTTPGET=>true,
    CURLOPT_HTTPHEADER=>$headers,
    CURLOPT_RETURNTRANSFER=>true,
    CURLOPT_CONNECTTIMEOUT=>1,
    CURLOPT_TIMEOUT=>3,
  ]);
  $resp = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if (!is_string($resp) || $code < 200 || $code >= 300) {
    $cache[$cacheKey] = false;
    return null;
  }
  $j = json_decode($resp, true);
  if (!is_array($j)) {
    $cache[$cacheKey] = false;
    return null;
  }
  $cache[$cacheKey] = $j;
  return $j;
}

function llc_model_probe_llamacpp_props(string $base, array $headers, string $modelId): ?array {
  $j = llc_model_probe_llamacpp_props_json($base, $headers, $modelId);
  if (!is_array($j)) return null;
  $cap = llc_model_capabilities_from_metadata($j, 'llama.cpp:/props');
  return $cap['image'] === null ? null : $cap;
}

function llc_model_probe_llamacpp_context(string $base, array $headers, string $modelId): ?int {
  $j = llc_model_probe_llamacpp_props_json($base, $headers, $modelId);
  if (!is_array($j)) return null;
  $settings = is_array($j['default_generation_settings'] ?? null) ? $j['default_generation_settings'] : null;
  $raw = $settings['n_ctx'] ?? null;
  if (!is_numeric($raw)) return null;
  $n = (int)$raw;
  return $n > 0 ? $n : null;
}

/** Identify native engines from the model-list owner, not the model name. */
function llc_model_backend_from_metadata(array $model): string {
  $owner = strtolower(trim((string)($model['owned_by'] ?? '')));
  if (in_array($owner, ['llamacpp', 'llama.cpp', 'llama-cpp'], true) ||
      (str_contains($owner, 'llama') && str_contains($owner, 'cpp'))) return 'llamacpp';
  if (in_array($owner, ['strata', 'gufo'], true)) return $owner;
  return '';
}

function llc_backend_supports_prompt_progress(string $backend): bool {
  return in_array($backend, ['llamacpp', 'strata', 'gufo'], true);
}

/** Shared streaming extension; llama.cpp alone gets its native ping option. */
function llc_apply_prompt_progress_options(array &$payload, string $backend): void {
  if (!llc_backend_supports_prompt_progress($backend)) return;
  if (($payload['stream'] ?? true) === false) {
    if ($backend !== 'llamacpp') unset($payload['return_progress']);
    return;
  }
  // New engines may be running older releases: allow an explicit opt-out.
  if ($backend !== 'llamacpp' && ($payload['return_progress'] ?? null) === false) {
    unset($payload['return_progress']);
    return;
  }
  $payload['return_progress'] = true;
  if ($backend === 'llamacpp') $payload['sse_ping_interval'] = 1;
}

function llc_collect_models(PDO $db, array $u): array {
  $uid = (string)($u['id'] ?? '');
  // Internal call: we must keep global connection secrets available so the server
  // can query remote /models even for inherited users.
  $cons0 = llc_connections_for_user($db, $u, true, true);
  llc_cgpt_debug_inventory($db,$u,$cons0,'models');
  // Dedup connections defensively (superadmins can otherwise see the same row twice).
  $cons = [];
  $seenC = [];
  foreach ($cons0 as $c) {
    $cid = (string)($c['id'] ?? '');
    if ($cid === '' || isset($seenC[$cid])) continue;
    $seenC[$cid] = true;
    $cons[] = $c;
  }
  $models = [];
  $errors = [];

  $chatgptStatus=[];
  $cached=json_decode((string)llc_get_setting($db,$uid,'models_cache_json'),true);
  $cached=is_array($cached)?$cached:[];
  $reqs = [];
  foreach ($cons as $c) {
    if ((int)($c['enabled'] ?? 1) !== 1) {
      if (llc_cgpt_is($c)) llc_cgpt_debug('models_skipped',['connection_id'=>llc_cgpt_debug_id((string)$c['id']),'reason'=>'connection_disabled']);
      continue;
    }
    if (function_exists('llc_claude_is') && llc_claude_is($c)) {
      try { $models=array_merge($models,llc_claude_models($c)); }
      catch (Throwable $e) { $errors[]=['connection_id'=>(string)$c['id'],'label'=>(string)$c['label'],'error'=>$e->getMessage()]; }
      continue;
    }
    if (llc_cgpt_is($c)) {
      if (!llc_cgpt_enabled()) continue;
      $diag=['connection_id'=>llc_cgpt_debug_id((string)$c['id'])];
      llc_cgpt_debug('models_start',$diag);
      try {
        $found=llc_cgpt_models($c);
        $models=array_merge($models,$found);
        $chatgptStatus[(string)$c['id']]=count($found)?'ok':'no_models';
        llc_cgpt_debug('models_result',$diag+['count'=>count($found),'empty'=>count($found)===0]);
      } catch (Throwable $e) {
        $cid=(string)$c['id'];
        $needsLogin=$e instanceof LLCChatGPTReconnectRequired || $e->getMessage()==='ChatGPT credentials missing; please reconnect';
        $chatgptStatus[$cid]=$needsLogin?'reconnect_required':'unavailable';
        llc_cgpt_debug('models_failed',$diag+llc_cgpt_debug_failure($e));
        $errors[]=['connection_id'=>$cid,'label'=>(string)$c['label'],'error'=>$needsLogin?'ChatGPT sign-in required.':'ChatGPT models temporarily unavailable.','code'=>$chatgptStatus[$cid]];
        // Preserve the last known list only for temporary failures of this enabled, accessible connection.
        if (!$needsLogin) {
          $retained=0;
          foreach ($cached as $m) {
            if (!is_array($m) || ($m['connection_id']??'')!==$cid) continue;
            $m['chatgpt_stale']=true; $models[]=$m; ++$retained;
          }
          llc_cgpt_debug('model_cache_retained',$diag+['count'=>$retained]);
        }
      }
      continue;
    }
    $cid = (string)($c['id'] ?? '');
    if ($cid === '') continue;
    $label = trim((string)($c['label'] ?? ''));
    if ($label === '') $label = $cid;
    $base = llc_norm_base((string)($c['base_url'] ?? ''));
    if ($base === '') continue;

    // In some environments, the connection list may be returned without secrets
    // even for internal callers. Resolve the full row (with secrets) defensively.
    $key0 = trim((string)($c['api_key'] ?? ''));
    $hdr0 = trim((string)($c['headers'] ?? ''));
    if ($key0 === '' && $hdr0 === '') {
      $full = llc_conn_resolve($db, $u, $cid);
      if (is_array($full)) $c = $full;
    }

    $url = $base . '/models';
    $hdrs = ['Accept: application/json'];
    $key = (string)($c['api_key'] ?? '');
    if (trim($key) !== '') $hdrs[] = 'Authorization: Bearer ' . $key;
    if (!empty($c['headers'])) $hdrs = array_merge($hdrs, llc_custom_headers((string)$c['headers']));

    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_HTTPGET => true,
      CURLOPT_HTTPHEADER => $hdrs,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => 2,
      CURLOPT_TIMEOUT => 5,
    ]);

    $reqs[] = [
      'cid' => $cid,
      'label' => $label,
      'prefix' => trim((string)($c['prefix'] ?? '')),
      'base' => $base,
      'headers' => $hdrs,
      'readonly' => (int)($c['readonly'] ?? 0),
      'ch' => $ch
    ];
  }

  // Query all enabled connections concurrently; overall wall-clock stays low even if one is offline.
  if (!empty($reqs)) {
    $mh = curl_multi_init();
    foreach ($reqs as $r) curl_multi_add_handle($mh, $r['ch']);

    $start = microtime(true);
    $active = null;
    $mrc = CURLM_OK;

    // Allow more time for multiple endpoints without stalling the UI forever.
    // (Still bounded; individual handles already have CURLOPT_TIMEOUT.)
    $maxWall = 9.5;

    // Prime.
    do {
      $mrc = curl_multi_exec($mh, $active);
    } while ($mrc === CURLM_CALL_MULTI_PERFORM);

    while ($active && $mrc === CURLM_OK) {
      if ((microtime(true) - $start) >= $maxWall) break;

      $rc = curl_multi_select($mh, 0.5);
      // curl_multi_select may return -1 spuriously; avoid a tight loop.
      if ($rc === -1) usleep(100000);

      do {
        $mrc = curl_multi_exec($mh, $active);
      } while ($mrc === CURLM_CALL_MULTI_PERFORM);
    }

    foreach ($reqs as $r) {
      $ch = $r['ch'];
      $resp = curl_multi_getcontent($ch);
      $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
      $err  = curl_error($ch);
      $errno = curl_errno($ch);

      curl_multi_remove_handle($mh, $ch);
      curl_close($ch);

      if (!is_string($resp) || $code < 200 || $code >= 300) {
        $msg = $err ?: (($errno === CURLE_OPERATION_TIMEDOUT) ? 'Timeout' : ('HTTP ' . $code));
        $errors[] = ['connection_id'=>$r['cid'],'label'=>$r['label'],'error'=>$msg];
        continue;
      }

      $j = json_decode($resp, true);
      if (!is_array($j) || !isset($j['data']) || !is_array($j['data'])) {
        $errors[] = ['connection_id'=>$r['cid'],'label'=>$r['label'],'error'=>'Invalid /models response'];
        continue;
      }

      foreach ($j['data'] as $it) {
        if (!is_array($it) || !isset($it['id'])) continue;
        $mid = (string)$it['id'];
        if ($mid === '') continue;
        $display = ($r['prefix'] !== '') ? ($r['prefix'] . '.' . $mid) : $mid;
        $capabilities = llc_model_capabilities_from_metadata($it, 'models');
        $backendType = llc_model_backend_from_metadata($it);
        $looksLikeLlamaCpp = ($backendType === 'llamacpp');

        // For OpenRouter and other OpenAI-compatible providers, /models is the
        // source of truth for the advertised maximum context window. For
        // llama.cpp deliberately does not use a /models context value here:
        // the UI requests the effective runtime n_ctx from /props instead.
        $contextWindow = null;
        if (!$looksLikeLlamaCpp && is_numeric($it['context_length'] ?? null)) {
          $ctx = (int)$it['context_length'];
          if ($ctx > 0) $contextWindow = $ctx;
        }

        if ($capabilities['image'] === null && $looksLikeLlamaCpp) {
          $probed = llc_model_probe_llamacpp_models((string)($r['base'] ?? ''), (array)($r['headers'] ?? []), $mid);
          if (!is_array($probed)) $probed = llc_model_probe_llamacpp_props((string)($r['base'] ?? ''), (array)($r['headers'] ?? []), $mid);
          if (is_array($probed)) $capabilities = $probed;
        }
        $management = null;
        $statusObj = is_array($it['status'] ?? null) ? $it['status'] : null;
        $statusValue = strtolower(trim((string)($statusObj['value'] ?? '')));
        $routerStates = ['unloaded','loading','loaded','sleeping','downloading','failed'];
        if ($looksLikeLlamaCpp && is_array($statusObj) && in_array($statusValue, $routerStates, true)) {
          $safeStatus = ['value'=>$statusValue];
          if (array_key_exists('failed', $statusObj)) $safeStatus['failed'] = (bool)$statusObj['failed'];
          if (array_key_exists('exit_code', $statusObj) && is_numeric($statusObj['exit_code'])) $safeStatus['exit_code'] = (int)$statusObj['exit_code'];
          // Only expose the small loading-progress subset the UI needs. Router
          // status objects can contain additional implementation details (for
          // example download metadata or local paths) that do not belong in the browser.
          if ($statusValue === 'loading' && is_array($statusObj['progress'] ?? null)) {
            $p = $statusObj['progress'];
            $stages = [];
            if (is_array($p['stages'] ?? null)) {
              foreach (array_slice($p['stages'], 0, 16) as $stage) {
                $stage = trim((string)$stage);
                if ($stage !== '') $stages[] = $stage;
              }
            }
            $safeStatus['progress'] = [
              'stages'=>$stages,
              'current'=>trim((string)($p['current'] ?? '')),
              'value'=>is_numeric($p['value'] ?? null) ? max(0.0, min(1.0, (float)$p['value'])) : null,
            ];
          }
          $management = [
            'type'=>'llamacpp_router',
            'status'=>$safeStatus,
            'can_unload'=>((int)($r['readonly'] ?? 0) === 0) ? 1 : 0,
          ];
        }
        $models[] = [
          'key' => $r['cid'] . '::' . $mid,
          'id' => $mid,
          'label' => $display,
          'connection_id' => $r['cid'],
          'connection_label' => $r['label'],
          'connection_prefix' => $r['prefix'],
          'capabilities' => $capabilities,
          'backend' => $backendType !== '' ? ['type'=>$backendType] : null,
          'context_window' => $contextWindow,
          'management' => $management,
        ];
      }
    }

    curl_multi_close($mh);
  }

  // Stable sort: group by connection label then model id
  usort($models, function($a,$b){
    $ca = (string)($a['connection_label'] ?? '');
    $cb = (string)($b['connection_label'] ?? '');
    if ($ca !== $cb) return strcasecmp($ca,$cb);
    return strcasecmp((string)$a['id'], (string)$b['id']);
  });

  // Dedup exact keys only
  $seen=[]; $out=[];
  foreach ($models as $m){
    $k=(string)($m['key']??'');
    if ($k==='' || isset($seen[$k])) continue;
    $seen[$k]=true; $out[]=$m;
  }

  return ['models'=>$out,'errors'=>$errors,'chatgpt_status'=>$chatgptStatus];
}

/**
 * Merge a streamed fragment without duplicating providers that resend the full
 * accumulated value instead of only the delta.
 */
function llc_stream_merge_fragment(string $current, string $incoming): string {
  if ($incoming === '') return $current;
  if ($current === '') return $incoming;
  if ($incoming === $current || str_starts_with($current, $incoming)) return $current;
  if (str_starts_with($incoming, $current)) return $incoming;
  return $current . $incoming;
}

/**
 * Merge OpenAI-style streamed tool_call deltas. A number of compatible servers
 * omit indexes, repeat complete fields, or use the legacy function_call shape;
 * this normalizes those variants into one stable assistant message.
 */
function llc_stream_merge_tool_calls(array &$calls, $incoming): void {
  if (!is_array($incoming)) return;

  // A single legacy-like call may arrive as an object rather than a list.
  if (isset($incoming['function']) || isset($incoming['id']) || isset($incoming['index'])) {
    $incoming = [$incoming];
  }

  foreach ($incoming as $fallbackIndex => $piece) {
    if (!is_array($piece)) continue;

    $idx = null;
    if (isset($piece['index']) && is_numeric($piece['index'])) {
      $idx = (int)$piece['index'];
    } else {
      $pieceId = trim((string)($piece['id'] ?? ''));
      if ($pieceId !== '') {
        foreach ($calls as $knownIndex => $knownCall) {
          if ((string)($knownCall['id'] ?? '') === $pieceId) {
            $idx = (int)$knownIndex;
            break;
          }
        }
      }
      if ($idx === null) {
        if (count($calls) === 1 && !isset($piece['id'])) {
          $idx = (int)array_key_first($calls);
        } elseif (is_numeric($fallbackIndex) && !isset($calls[(int)$fallbackIndex])) {
          $idx = (int)$fallbackIndex;
        } else {
          $idx = empty($calls) ? 0 : (max(array_map('intval', array_keys($calls))) + 1);
        }
      }
    }

    if (!isset($calls[$idx]) || !is_array($calls[$idx])) {
      $calls[$idx] = [
        'id' => '',
        'type' => 'function',
        'function' => ['name'=>'', 'arguments'=>''],
      ];
    }

    $pieceId = (string)($piece['id'] ?? '');
    if ($pieceId !== '') $calls[$idx]['id'] = llc_stream_merge_fragment((string)($calls[$idx]['id'] ?? ''), $pieceId);

    $pieceType = (string)($piece['type'] ?? '');
    if ($pieceType !== '') $calls[$idx]['type'] = $pieceType;

    $fn = $piece['function'] ?? null;
    if (!is_array($fn)) continue;
    if (!isset($calls[$idx]['function']) || !is_array($calls[$idx]['function'])) {
      $calls[$idx]['function'] = ['name'=>'', 'arguments'=>''];
    }
    if (isset($fn['name']) && is_string($fn['name'])) {
      $calls[$idx]['function']['name'] = llc_stream_merge_fragment((string)($calls[$idx]['function']['name'] ?? ''), $fn['name']);
    }
    if (array_key_exists('arguments', $fn)) {
      $argsPart = is_string($fn['arguments'])
        ? $fn['arguments']
        : json_encode($fn['arguments'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
      if (is_string($argsPart)) {
        $calls[$idx]['function']['arguments'] = llc_stream_merge_fragment((string)($calls[$idx]['function']['arguments'] ?? ''), $argsPart);
      }
    }
  }
}

/**
 * Normalize llama.cpp's streamed prompt_progress object before exposing it to
 * the browser. Only the documented numeric fields are forwarded.
 */
function llc_prompt_progress_sse_payload(array $j): ?array {
  $p = $j['prompt_progress'] ?? null;
  if (!is_array($p)) return null;
  if (!is_numeric($p['total'] ?? null) || !is_numeric($p['cache'] ?? null) || !is_numeric($p['processed'] ?? null)) {
    return null;
  }

  $total = max(0, (int)$p['total']);
  $cache = max(0, min($total, (int)$p['cache']));
  $processed = max(0, min($total, (int)$p['processed']));
  $timeMs = is_numeric($p['time_ms'] ?? null) ? max(0.0, (float)$p['time_ms']) : null;

  $out = [
    'type'=>'prompt_progress',
    'total'=>$total,
    'cache'=>$cache,
    'processed'=>$processed,
  ];
  if ($timeMs !== null) $out['time_ms'] = $timeMs;
  // Numeric telemetry only: distinguish real upstream progress from the UI's
  // pending indicator when diagnosing a local engine.
  llc_dbg_log('prompt_progress_upstream', $out);
  return $out;
}

/**
 * Prompt processing is over as soon as the model starts emitting any kind of
 * generation output. Tool calls count too: an agentic turn may generate no
 * visible text before invoking a tool.
 */
function llc_chat_chunk_started_generation(array $j): bool {
  $choice0 = $j['choices'][0] ?? null;
  if (!is_array($choice0)) return false;

  if (array_key_exists('finish_reason', $choice0) && $choice0['finish_reason'] !== null) return true;

  foreach (['delta','message'] as $containerKey) {
    $part = $choice0[$containerKey] ?? null;
    if (!is_array($part)) continue;

    foreach (['content','reasoning','reasoning_content'] as $key) {
      if (isset($part[$key]) && is_string($part[$key]) && $part[$key] !== '') return true;
    }
    if (!empty($part['tool_calls']) || !empty($part['function_call'])) return true;
  }
  return false;
}

/**
 * Stream one tool-capable model turn to the browser while simultaneously
 * rebuilding the structured assistant message needed for the next tool-loop
 * iteration. A normal answer therefore streams exactly like the non-tool path;
 * only an actual tool_call changes control flow.
 *
 * Returns: ['message'=>array, 'finish_reason'=>string, 'stats'=>?array,
 *           'visible_content'=>string, 'reasoning_content'=>string]
 */
function llc_stream_tool_turn_to_sse(
  string $url,
  array $hdrs,
  array $payload,
  string $previousVisibleContent = '',
  string $previousReasoningContent = '',
  string $toolActivityPrefix = '',
  string $iterationActivityId = '',
  int $iteration = 0,
  bool $showPendingProgress = false
): array {
  $inThink = false;
  $thinkCarry = '';
  $content = '';
  $visibleContent = '';
  $paragraphBoundaryPending = trim($previousVisibleContent) !== '';
  $reasoningContent = '';
  $reasoningBoundaryPending = trim($previousReasoningContent) !== '';
  $reasoningFields = ['reasoning'=>'', 'reasoning_content'=>''];
  $role = 'assistant';
  $toolCalls = [];
  $legacyFunctionCall = ['name'=>'', 'arguments'=>''];
  $toolPreviewStates = [];
  $toolPreviewCommentaryEmitted = false;
  $lastToolCommentaryAt = 0.0;
  $lastToolCommentaryTitle = '';
  $turnStartedAt = microtime(true);
  $delivery = ['content_events'=>0, 'reasoning_events'=>0, 'tool_events'=>0, 'first_tool_ms'=>null, 'last_tool_ms'=>null];
  if ($toolActivityPrefix === '') $toolActivityPrefix = 'tool_stream_';
  $finishReason = '';
  $stats = null;
  $usageCountsSeen = false;
  $sawJsonEvent = false;
  $sawDoneMarker = false;
  $lastPingAt = microtime(true);
  $rawBody = '';
  $buf = '';
  $promptProgressActive = $showPendingProgress && ($payload['stream'] ?? true) !== false && ($payload['return_progress'] ?? null) === true;
  if ($promptProgressActive) llc_sse_send(['type'=>'prompt_progress','pending'=>true]);
  $lastLiveUsageTokens = 0;
  $lastLiveUsageAt = 0.0;

  $emitVisibleContent = function(string $chunk) use (
    &$visibleContent, &$paragraphBoundaryPending, $previousVisibleContent
  ): void {
    if ($chunk === '') return;
    $out = $chunk;
    if ($paragraphBoundaryPending) {
      $out = llc_tool_turn_paragraph_separator($previousVisibleContent, $chunk) . $chunk;
      $paragraphBoundaryPending = false;
    }
    $visibleContent .= $out;
    llc_sse_send(['type'=>'content','delta'=>$out]);
  };

  $emitReasoning = function(string $chunk) use (
    &$reasoningContent, &$reasoningBoundaryPending, $previousReasoningContent
  ): void {
    if ($chunk === '') return;
    $out = $chunk;
    if ($reasoningBoundaryPending) {
      $out = llc_tool_turn_paragraph_separator($previousReasoningContent, $chunk) . $chunk;
      $reasoningBoundaryPending = false;
    }
    $reasoningContent .= $out;
    llc_sse_send(['type'=>'reasoning','delta'=>$out]);
  };

  $emitContent = function(string $chunk) use (&$inThink, &$thinkCarry, $emitVisibleContent, $emitReasoning): void {
    if ($chunk === '') return;
    $parts = llc_split_think_stream($chunk, $inThink, $thinkCarry);
    if ($parts['reasoning'] !== '') $emitReasoning($parts['reasoning']);
    if ($parts['content'] !== '') $emitVisibleContent($parts['content']);
  };

  $updateToolPreviews = function(array &$calls, bool $force = false) use (&$toolPreviewStates, &$toolPreviewCommentaryEmitted, &$lastToolCommentaryAt, &$lastToolCommentaryTitle, $toolActivityPrefix, $iterationActivityId): void {
    $argumentBytes = 0;
    foreach ($calls as $idx => $call) {
      if (!is_array($call)) continue;
      $fn = is_array($call['function'] ?? null) ? $call['function'] : [];
      $argsRaw = $fn['arguments'] ?? '';
      if (is_string($argsRaw)) $argumentBytes += strlen($argsRaw);
      $name = trim((string)($fn['name'] ?? ''));
      if ($name === '') continue;
      $spec = llc_stream_tool_preview_spec($name);
      if (!is_array($spec)) continue;
      $key = (string)$idx;
      if (!isset($toolPreviewStates[$key]) || !is_array($toolPreviewStates[$key])) {
        $safeIndex = preg_replace('/[^A-Za-z0-9_.:-]+/', '_', $key) ?? $key;
        $toolPreviewStates[$key] = llc_stream_tool_preview_state($spec, $toolActivityPrefix . $safeIndex);
      }
      $toolPreviewStates[$key]['tool_name'] = $name;
      if (!is_string($argsRaw)) {
        $argsRaw = json_encode($argsRaw, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
      }
      if (is_string($argsRaw)) llc_stream_tool_preview_feed($toolPreviewStates[$key], $argsRaw);
    }
    // A tool-call turn can spend minutes producing arguments without ordinary
    // assistant text. Even tools with no safe live preview must be visible.
    // Update the existing iteration row, not a new activity for every chunk.
    if ($iterationActivityId !== '' && !empty($calls)) {
      $now = microtime(true);
      $title = !empty($toolPreviewStates) ? 'Preparing tool action…' : 'Generating tool arguments…';
      if (empty($toolPreviewStates) && $argumentBytes > 0) {
        $title .= ' · ' . number_format($argumentBytes, 0, '.', ',') . ' B';
      }
      if (!$toolPreviewCommentaryEmitted || ($title !== $lastToolCommentaryTitle && ($force || ($now - $lastToolCommentaryAt) >= 0.25))) {
        llc_sse_send([
          'type'=>'activity',
          'event'=>[
            'id'=>$iterationActivityId,
            'kind'=>'commentary',
            'status'=>'running',
            'title'=>$title,
            'ts'=>(int)round($now * 1000),
          ],
        ]);
        $toolPreviewCommentaryEmitted = true;
        $lastToolCommentaryAt = $now;
        $lastToolCommentaryTitle = $title;
      }
    }
    llc_stream_tool_preview_emit_states($toolPreviewStates, $force);
  };

  $consumeJson = function(array $j) use (
    &$sawJsonEvent, &$stats, &$usageCountsSeen, &$finishReason, &$role, &$content, &$promptProgressActive,
    &$reasoningFields, &$toolCalls, &$legacyFunctionCall, &$lastLiveUsageTokens, &$lastLiveUsageAt,
    &$delivery, $turnStartedAt, $iteration, $emitContent, $emitReasoning, $updateToolPreviews
  ): void {
    $sawJsonEvent = true;

    $promptProgress = llc_prompt_progress_sse_payload($j);
    if (is_array($promptProgress)) {
      $promptProgressActive = true;
      llc_sse_send($promptProgress);
    }
    if ($promptProgressActive && llc_chat_chunk_started_generation($j)) {
      $promptProgressActive = false;
      llc_sse_send(['type'=>'prompt_progress_done']);
    }

    llc_accumulate_upstream_speed_stats($j, $stats, $usageCountsSeen);

    $choice0 = $j['choices'][0] ?? null;
    $delta = is_array($choice0) && is_array($choice0['delta'] ?? null) ? $choice0['delta'] : null;
    $msg = is_array($choice0) && is_array($choice0['message'] ?? null) ? $choice0['message'] : null;
    if (!is_array($msg) && is_array($j['message'] ?? null)) $msg = $j['message'];

    // Metadata only: diagnose providers which buffer tool calls until the end.
    // Never log prompts, raw arguments or generated file contents here.
    $hasContent = $hasReasoning = $hasTools = false;
    foreach ([$delta, $msg] as $source) {
      if (!is_array($source)) continue;
      $hasContent = $hasContent || llc_msg_content_to_text($source['content'] ?? '') !== '';
      foreach (['reasoning', 'reasoning_content'] as $rk) {
        $hasReasoning = $hasReasoning || (is_string($source[$rk] ?? null) && $source[$rk] !== '');
      }
      $hasTools = $hasTools || !empty($source['tool_calls']) || !empty($source['function_call']);
    }
    if ($hasContent) $delivery['content_events']++;
    if ($hasReasoning) $delivery['reasoning_events']++;
    if ($hasTools) {
      $delivery['tool_events']++;
      $ms = (int)round((microtime(true) - $turnStartedAt) * 1000);
      if ($delivery['first_tool_ms'] === null) $delivery['first_tool_ms'] = $ms;
      $delivery['last_tool_ms'] = $ms;
    }

    if (is_array($choice0) && array_key_exists('finish_reason', $choice0) && $choice0['finish_reason'] !== null) {
      $finishReason = (string)$choice0['finish_reason'];
    }

    if (is_array($delta) && isset($delta['role']) && is_string($delta['role']) && $delta['role'] !== '') $role = $delta['role'];
    if (is_array($msg) && isset($msg['role']) && is_string($msg['role']) && $msg['role'] !== '') $role = $msg['role'];

    // Provider-native reasoning fields are streamed to the existing collapsible
    // reasoning UI and retained in the assistant message for compatible models.
    if (is_array($delta)) {
      foreach (['reasoning','reasoning_content'] as $rk) {
        if (isset($delta[$rk]) && is_string($delta[$rk]) && $delta[$rk] !== '') {
          $reasoningFields[$rk] .= $delta[$rk];
          $emitReasoning($delta[$rk]);
        }
      }
    }
    if (is_array($msg)) {
      foreach (['reasoning','reasoning_content'] as $rk) {
        if (!isset($msg[$rk]) || !is_string($msg[$rk]) || $msg[$rk] === '') continue;
        $before = $reasoningFields[$rk];
        $after = llc_stream_merge_fragment($before, $msg[$rk]);
        $suffix = (str_starts_with($after, $before)) ? substr($after, strlen($before)) : $msg[$rk];
        $reasoningFields[$rk] = $after;
        if ($suffix !== '') $emitReasoning($suffix);
      }
    }

    if (is_array($delta) && isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
      $content .= $delta['content'];
      $emitContent($delta['content']);
    } elseif (is_array($msg) && array_key_exists('content', $msg)) {
      $incomingText = llc_msg_content_to_text($msg['content']);
      if ($incomingText !== '') {
        $before = $content;
        $after = llc_stream_merge_fragment($before, $incomingText);
        $suffix = (str_starts_with($after, $before)) ? substr($after, strlen($before)) : $incomingText;
        $content = $after;
        if ($suffix !== '') $emitContent($suffix);
      }
    }

    if (is_array($delta) && isset($delta['tool_calls'])) llc_stream_merge_tool_calls($toolCalls, $delta['tool_calls']);
    if (is_array($msg) && isset($msg['tool_calls'])) llc_stream_merge_tool_calls($toolCalls, $msg['tool_calls']);
    if (!empty($toolCalls)) $updateToolPreviews($toolCalls);

    foreach ([$delta, $msg] as $source) {
      if (!is_array($source) || !is_array($source['function_call'] ?? null)) continue;
      $fc = $source['function_call'];
      if (isset($fc['name']) && is_string($fc['name'])) {
        $legacyFunctionCall['name'] = llc_stream_merge_fragment($legacyFunctionCall['name'], $fc['name']);
      }
      if (array_key_exists('arguments', $fc)) {
        $argPart = is_string($fc['arguments'])
          ? $fc['arguments']
          : json_encode($fc['arguments'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($argPart)) $legacyFunctionCall['arguments'] = llc_stream_merge_fragment($legacyFunctionCall['arguments'], $argPart);
      }
    }
    if (empty($toolCalls) && ($legacyFunctionCall['name'] !== '' || $legacyFunctionCall['arguments'] !== '')) {
      $legacyPreview = [0=>['function'=>$legacyFunctionCall]];
      $updateToolPreviews($legacyPreview);
    }

    // Tool-call arguments are model output too, but unlike ordinary assistant text
    // they are not forwarded as content/reasoning deltas. Give the browser a
    // lightweight live estimate so its completion-token counter does not freeze
    // for the entire duration of an agent/tool-call turn. Exact upstream usage,
    // when available, still replaces this estimate at the end of the turn.
    $usageText = $content;
    foreach ($reasoningFields as $__rv) if (is_string($__rv) && $__rv !== '') $usageText .= "\n" . $__rv;
    if (!empty($toolCalls)) {
      $__tc = json_encode($toolCalls, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
      if (is_string($__tc)) $usageText .= "\n" . $__tc;
    } elseif ($legacyFunctionCall['name'] !== '' || $legacyFunctionCall['arguments'] !== '') {
      $__fc = json_encode($legacyFunctionCall, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
      if (is_string($__fc)) $usageText .= "\n" . $__fc;
    }
    $liveTokens = llc_estimate_text_tokens($usageText);
    $liveNow = microtime(true);
    if ($liveTokens > 0 && (
      $liveTokens >= ($lastLiveUsageTokens + 8) ||
      ($liveNow - $lastLiveUsageAt) >= 0.20
    )) {
      $lastLiveUsageTokens = $liveTokens;
      $lastLiveUsageAt = $liveNow;
      llc_sse_send([
        'type'=>'agent_turn_progress',
        'turn'=>$iteration,
        'completion_tokens_estimate'=>$liveTokens,
      ]);
    }
  };

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => $hdrs,
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_HEADER => false,
    CURLOPT_TIMEOUT => 0,
    CURLOPT_CONNECTTIMEOUT => 20,
  ]);

  curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) use (&$buf, &$rawBody, &$sawDoneMarker, $consumeJson) {
    if (connection_aborted()) return 0;
    if (strlen($rawBody) < 1048576) $rawBody .= substr($data, 0, 1048576 - strlen($rawBody));
    $buf .= $data;

    while (true) {
      $pos = strpos($buf, "\n");
      if ($pos === false) break;
      $line = trim(substr($buf, 0, $pos));
      $buf = substr($buf, $pos + 1);
      if ($line === '' || !str_starts_with($line, 'data:')) continue;

      $eventData = trim(substr($line, 5));
      if ($eventData === '[DONE]') {
        $sawDoneMarker = true;
        continue;
      }
      $decoded = json_decode($eventData, true);
      if (is_array($decoded)) $consumeJson($decoded);
    }

    @ob_flush(); @flush();
    return strlen($data);
  });

  $mh = curl_multi_init();
  curl_multi_add_handle($mh, $ch);
  $active = null;
  $mrc = CURLM_OK;

  do {
    do {
      $mrc = curl_multi_exec($mh, $active);
    } while ($mrc === CURLM_CALL_MULTI_PERFORM);

    $now = microtime(true);
    if (($now - $lastPingAt) >= 15.0) {
      llc_sse_send(['type'=>'ping']);
      $lastPingAt = $now;
    }

    if (connection_aborted()) break;
    if ($active) {
      $selected = curl_multi_select($mh, 1.0);
      if ($selected === -1) usleep(10000);
    }
  } while ($active && $mrc === CURLM_OK);

  $curlErr = curl_error($ch);
  $curlErrNo = curl_errno($ch);
  $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

  curl_multi_remove_handle($mh, $ch);
  curl_multi_close($mh);
  curl_close($ch);

  if (connection_aborted()) exit;
  if (($curlErrNo !== 0 || ($httpCode !== 0 && ($httpCode < 200 || $httpCode >= 300))) && $promptProgressActive) {
    $promptProgressActive = false;
    llc_sse_send(['type'=>'prompt_progress_done']);
  }
  if ($curlErrNo !== 0) {
    $error = 'Upstream error: ' . ($curlErr ?: ('cURL errno ' . $curlErrNo));
    llc_stream_tool_preview_fail_states($toolPreviewStates, $error);
    throw new RuntimeException($error);
  }
  if ($httpCode !== 0 && ($httpCode < 200 || $httpCode >= 300)) {
    $error = 'Upstream HTTP ' . $httpCode . ': ' . llc_status_clip(trim($rawBody), 600);
    llc_stream_tool_preview_fail_states($toolPreviewStates, $error);
    throw new RuntimeException($error);
  }

  // Compatibility fallback for servers that ignore stream=true and return one
  // ordinary JSON response.
  if (!$sawJsonEvent) {
    $decoded = json_decode(trim($rawBody), true);
    if (is_array($decoded)) $consumeJson($decoded);
  }

  if ($thinkCarry !== '') {
    if ($inThink) $emitReasoning($thinkCarry);
    else $emitVisibleContent($thinkCarry);
    $thinkCarry = '';
  }

  if ($promptProgressActive) {
    $promptProgressActive = false;
    llc_sse_send(['type'=>'prompt_progress_done']);
  }

  if (!$sawJsonEvent) throw new RuntimeException('Upstream returned no parseable streaming response');

  if (!empty($toolCalls)) {
    $updateToolPreviews($toolCalls, true);
  } elseif ($legacyFunctionCall['name'] !== '') {
    $legacyPreview = [0=>['function'=>$legacyFunctionCall]];
    $updateToolPreviews($legacyPreview, true);
  }

  if (empty($toolCalls) && $legacyFunctionCall['name'] !== '') {
    $toolCalls[] = [
      'id' => 'legacy_function_call_' . bin2hex(random_bytes(5)),
      'type' => 'function',
      'function' => $legacyFunctionCall,
    ];
  }

  if (($finishReason === 'tool_calls' || $finishReason === 'function_call') && empty($toolCalls)) {
    throw new RuntimeException('Upstream announced a tool call but returned no parseable tool data');
  }

  $toolActivityIds = [];
  if (!empty($toolCalls)) {
    ksort($toolCalls, SORT_NUMERIC);
    $normalized = [];
    foreach ($toolCalls as $idx => $tc) {
      if (!is_array($tc)) continue;
      if (trim((string)($tc['id'] ?? '')) === '') $tc['id'] = 'call_stream_' . $idx . '_' . bin2hex(random_bytes(4));
      if (trim((string)($tc['type'] ?? '')) === '') $tc['type'] = 'function';
      if (!is_array($tc['function'] ?? null)) $tc['function'] = ['name'=>'', 'arguments'=>''];
      if (!isset($tc['function']['arguments']) || !is_string($tc['function']['arguments'])) {
        $tc['function']['arguments'] = json_encode($tc['function']['arguments'] ?? new stdClass(), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
      }
      $normalized[] = $tc;
      $previewKey = (string)$idx;
      $toolActivityIds[] = isset($toolPreviewStates[$previewKey]['activity_id'])
        ? (string)$toolPreviewStates[$previewKey]['activity_id']
        : '';
    }
    $toolCalls = $normalized;
  }

  llc_dbg_log('tool_stream_delivery', $delivery + [
    'iter'=>$iteration,
    'elapsed_ms'=>(int)round((microtime(true) - $turnStartedAt) * 1000),
    'finish_reason'=>$finishReason,
    'tool_calls'=>count($toolCalls),
  ]);

  $message = [
    'role' => $role !== '' ? $role : 'assistant',
    'content' => $content !== '' ? $content : null,
  ];
  foreach ($reasoningFields as $rk => $rv) if ($rv !== '') $message[$rk] = $rv;
  if (!empty($toolCalls)) $message['tool_calls'] = $toolCalls;

  return [
    'message' => $message,
    'finish_reason' => $finishReason,
    'stats' => $stats,
    'done_marker' => $sawDoneMarker,
    'visible_content' => $visibleContent,
    'reasoning_content' => $reasoningContent,
    'tool_activity_ids' => $toolActivityIds,
    'completion_tokens_estimate' => $lastLiveUsageTokens,
  ];
}

/**
 * Stream an OpenAI-compatible upstream SSE response and forward it to our client SSE format.
 * Also keeps the client connection alive with pings.
 */
function llc_stream_upstream_to_sse(string $url, array $hdrs, array $payload, bool $showPendingProgress = false): void {
  // Split inline <think>...</think> blocks out of normal content during streaming.
  $inThink = false;
  $thinkCarry = '';

  // Track whether we already emitted a terminal 'done' event.
  $ended = false;
  $lastPingAt = microtime(true);
  $lastUpstreamAt = microtime(true);

  // Usage and timing may be reported in separate SSE frames.
  $statsSent = false;
  $stats = null;
  $usageCountsSeen = false;
  $promptProgressActive = $showPendingProgress && ($payload['stream'] ?? true) !== false && ($payload['return_progress'] ?? null) === true;
  if ($promptProgressActive) llc_sse_send(['type'=>'prompt_progress','pending'=>true]);

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => $hdrs,
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_HEADER => false,
    CURLOPT_TIMEOUT => 0,
    CURLOPT_CONNECTTIMEOUT => 20,
  ]);

  $buf = '';
  // Until an SSE data frame is actually observed, retain the upstream bytes as
  // a possible ordinary JSON completion. This is intentionally dormant for
  // normal streaming: as soon as the first data: frame arrives the fallback
  // buffer is discarded and the existing incremental path continues unchanged.
  $fallbackBody = '';
  $sawSseFrame = false;

  curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) use (&$buf, &$fallbackBody, &$sawSseFrame, &$inThink, &$thinkCarry, &$ended, &$lastUpstreamAt, &$statsSent, &$stats, &$usageCountsSeen, &$promptProgressActive) {
    if (connection_aborted()) return 0;
    $lastUpstreamAt = microtime(true);
    if (!$sawSseFrame) $fallbackBody .= $data;
    $buf .= $data;

    while (true) {
      $pos = strpos($buf, "\n");
      if ($pos === false) break;
      $line = trim(substr($buf, 0, $pos));
      $buf = substr($buf, $pos + 1);

      if ($line === '' || !str_starts_with($line, 'data:')) continue;
      if (!$sawSseFrame) {
        $sawSseFrame = true;
        $fallbackBody = '';
      }
      $payload = trim(substr($line, 5));
      if ($payload === '[DONE]') {
        if ($promptProgressActive) {
          $promptProgressActive = false;
          llc_sse_send(['type'=>'prompt_progress_done']);
        }
        if ($thinkCarry !== '') {
          llc_sse_send(['type'=>($inThink?'reasoning':'content'),'delta'=>$thinkCarry]);
          $thinkCarry = '';
        }
        if (!$ended) {
          $ended = true;
          llc_sse_send(['type'=>'done']);
        }
        continue;
      }

      $j = json_decode($payload, true);
      if (!is_array($j)) continue;

      $promptProgress = llc_prompt_progress_sse_payload($j);
      if (is_array($promptProgress)) {
        $promptProgressActive = true;
        llc_sse_send($promptProgress);
      }
      if ($promptProgressActive && llc_chat_chunk_started_generation($j)) {
        $promptProgressActive = false;
        llc_sse_send(['type'=>'prompt_progress_done']);
      }

      // Usage and timings can arrive in separate chunks. The browser merges
      // the fields, so do not discard later timing updates after seeing usage.
      if (llc_accumulate_upstream_speed_stats($j, $stats, $usageCountsSeen)) {
        $statsSent = true;
        llc_sse_send($stats);
      }

      $choice0 = $j['choices'][0] ?? null;
      $delta = (is_array($choice0) ? ($choice0['delta'] ?? null) : null);
      $msg = (is_array($choice0) ? ($choice0['message'] ?? null) : null);
      if (!is_array($msg)) $msg = ($j['message'] ?? null);

      if (is_array($delta)) {
        foreach (['reasoning','reasoning_content'] as $rk) {
          if (isset($delta[$rk]) && is_string($delta[$rk]) && $delta[$rk] !== '') {
            llc_sse_send(['type'=>'reasoning','delta'=>$delta[$rk]]);
          }
        }
      }
      if (is_array($msg)) {
        foreach (['reasoning','reasoning_content'] as $rk) {
          if (isset($msg[$rk]) && is_string($msg[$rk]) && $msg[$rk] !== '') {
            llc_sse_send(['type'=>'reasoning','delta'=>$msg[$rk]]);
          }
        }
      }

      $contentChunk = null;
      if (is_array($delta) && isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
        $contentChunk = $delta['content'];
      } elseif (is_array($msg) && isset($msg['content']) && is_string($msg['content']) && $msg['content'] !== '') {
        $contentChunk = $msg['content'];
      }

      if (is_string($contentChunk) && $contentChunk !== '') {
        $parts = llc_split_think_stream($contentChunk, $inThink, $thinkCarry);
        if ($parts['reasoning'] !== '') llc_sse_send(['type'=>'reasoning','delta'=>$parts['reasoning']]);
        if ($parts['content'] !== '') llc_sse_send(['type'=>'content','delta'=>$parts['content']]);
      }
    }

    @ob_flush(); @flush();
    return strlen($data);
  });

  $mh = curl_multi_init();
  curl_multi_add_handle($mh, $ch);
  $active = null;

  do {
    do {
      $mrc = curl_multi_exec($mh, $active);
    } while ($mrc === CURLM_CALL_MULTI_PERFORM);

    $now = microtime(true);
    if (($now - $lastPingAt) >= 15.0) {
      llc_sse_send(['type'=>'ping']);
      $lastPingAt = $now;
    }

    if (connection_aborted()) {
      break;
    }

    if ($active) curl_multi_select($mh, 1.0);
  } while ($active && $mrc === CURLM_OK);

  $curlErr = curl_error($ch);
  $curlErrNo = curl_errno($ch);
  $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

  curl_multi_remove_handle($mh, $ch);
  curl_multi_close($mh);
  curl_close($ch);

  if (connection_aborted()) exit;

  if ($curlErrNo !== 0) llc_sse_error('Upstream error: ' . ($curlErr ?: ('cURL errno ' . $curlErrNo)));
  if ($httpCode !== 0 && ($httpCode < 200 || $httpCode >= 300)) llc_sse_error('Upstream HTTP ' . $httpCode);

  // Compatibility path for stream=false (or a compatible server that ignores
  // stream=true and returns one normal chat-completions JSON object). The client
  // still receives the same content/reasoning/stats/done SSE events, just all at
  // once after the upstream request finishes.
  if (!$sawSseFrame && trim($fallbackBody) !== '') {
    $j = json_decode(trim($fallbackBody), true);
    if (!is_array($j)) llc_sse_error('Upstream returned invalid JSON response');
    if ($promptProgressActive) {
      $promptProgressActive = false;
      llc_sse_send(['type'=>'prompt_progress_done']);
    }
    llc_emit_nonstream_chat_completion_to_sse($j, $inThink, $thinkCarry, $statsSent);
  }

  if ($promptProgressActive) {
    $promptProgressActive = false;
    llc_sse_send(['type'=>'prompt_progress_done']);
  }

  if ($thinkCarry !== '') {
    llc_sse_send(['type'=>($inThink?'reasoning':'content'),'delta'=>$thinkCarry]);
    $thinkCarry = '';
  }
  if (!$ended) llc_sse_send(['type'=>'done']);
}

/**
 * Convert one ordinary OpenAI-compatible chat completion JSON response into
 * the same SSE event types the browser already consumes for streamed replies.
 */
function llc_emit_nonstream_chat_completion_to_sse(array $j, bool &$inThink, string &$thinkCarry, bool &$statsSent): void {
  if (isset($j['error'])) {
    $encodedError = is_array($j['error'])
      ? json_encode($j['error'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)
      : '';
    $upstreamError = is_array($j['error'])
      ? (string)($j['error']['message'] ?? ($encodedError !== false ? $encodedError : ''))
      : (string)$j['error'];
    llc_sse_error('Upstream error: ' . ($upstreamError !== '' ? $upstreamError : 'unknown error'));
  }

  if (!$statsSent) {
    $stats = llc_extract_upstream_speed_stats($j);
    if (is_array($stats)) {
      $statsSent = true;
      llc_sse_send($stats);
    }
  }

  $choice0 = $j['choices'][0] ?? null;
  $msg = (is_array($choice0) ? ($choice0['message'] ?? null) : null);
  if (!is_array($msg)) $msg = ($j['message'] ?? null);

  if (is_array($msg)) {
    foreach (['reasoning','reasoning_content'] as $rk) {
      if (isset($msg[$rk]) && is_string($msg[$rk]) && $msg[$rk] !== '') {
        llc_sse_send(['type'=>'reasoning','delta'=>$msg[$rk]]);
      }
    }
  }

  $content = is_array($msg) ? llc_msg_content_to_text($msg['content'] ?? '') : '';
  // A few older OpenAI-compatible servers use choices[0].text even on their
  // chat endpoint. Accept it only as a non-stream fallback.
  if ($content === '' && is_array($choice0) && isset($choice0['text']) && is_string($choice0['text'])) {
    $content = $choice0['text'];
  }

  if ($content !== '') {
    $parts = llc_split_think_stream($content, $inThink, $thinkCarry);
    if ($parts['reasoning'] !== '') llc_sse_send(['type'=>'reasoning','delta'=>$parts['reasoning']]);
    if ($parts['content'] !== '') llc_sse_send(['type'=>'content','delta'=>$parts['content']]);
  }
}

/** Combine separate terminal usage/timing frames without replacing full prompt
 * counts with freshly processed (uncached) timing counts. */
function llc_accumulate_upstream_speed_stats(array $j, ?array &$stats, bool &$usageCountsSeen): bool {
  $next = llc_extract_upstream_speed_stats($j);
  if ($next === null) return false;
  $usage = $j['usage'] ?? null;
  $hasUsageCounts = is_array($usage) && (
    is_numeric($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null) ||
    is_numeric($usage['completion_tokens'] ?? $usage['output_tokens'] ?? null) ||
    is_numeric($usage['total_tokens'] ?? null)
  );
  if ($usageCountsSeen && !$hasUsageCounts) {
    foreach (['prompt_tokens','completion_tokens','total_tokens'] as $key) {
      if (isset($stats[$key])) unset($next[$key]);
    }
  }
  $usageCountsSeen = $usageCountsSeen || $hasUsageCounts;
  $merged = array_replace($stats ?? [], $next);
  if ($merged === $stats) return false;
  $stats = $merged;
  return true;
}

/**
 * Extract prompt/generation speed stats from various OpenAI-compatible backends.
 * - llama.cpp typically returns {timings:{prompt_per_second,predicted_per_second,prompt_n,prompt_ms,predicted_n,predicted_ms}}
 * - Some servers only return token counts (usage / completion_token, etc.)
 *
 * Returns an SSE payload: {type:"stats", prompt_tps?, gen_tps?, prompt_tokens?, completion_tokens?, total_tokens?}
 */
function llc_extract_upstream_speed_stats(array $j): ?array {
  $tim = (isset($j['timings']) && is_array($j['timings'])) ? $j['timings'] : null;

  // llama.cpp sometimes exposes the same fields top-level (not nested under "timings").
  // Example keys: prompt_n, prompt_ms, prompt_per_second, predicted_n, predicted_ms, predicted_per_second.
  if ($tim === null) {
    $maybe = [];
    foreach (['prompt_n','prompt_ms','prompt_per_second','predicted_n','predicted_ms','predicted_per_second'] as $k) {
      if (array_key_exists($k, $j)) $maybe[$k] = $j[$k];
    }
    if (!empty($maybe)) $tim = $maybe;
  }

  $usage = null;
  if (isset($j['usage']) && is_array($j['usage'])) $usage = $j['usage'];

  // Normalize token counts
  $pt = null; $ct = null; $tt = null;

  $pickInt = function($arr, array $keys) {
    foreach ($keys as $k) {
      if (is_array($arr) && isset($arr[$k]) && is_numeric($arr[$k])) return (int)$arr[$k];
    }
    return null;
  };

  if (is_array($usage)) {
    $pt = $pickInt($usage, ['prompt_tokens','prompt_token','input_tokens','input_token']);
    $ct = $pickInt($usage, ['completion_tokens','completion_token','output_tokens','output_token','completion_token_count','output_token_count']);
    $tt = $pickInt($usage, ['total_tokens','total_token']);
    if ($tt === null && $pt !== null && $ct !== null) $tt = $pt + $ct;
  } else {
    $pt = $pickInt($j, ['prompt_tokens','prompt_token','input_tokens','input_token']);
    $ct = $pickInt($j, ['completion_tokens','completion_token','output_tokens','output_token','completion_token_count','output_token_count']);
    $tt = $pickInt($j, ['total_tokens','total_token']);
    if ($tt === null && $pt !== null && $ct !== null) $tt = $pt + $ct;
  }

  // If usage is missing, llama.cpp may expose counts top-level too.
  if ($pt === null && isset($j['prompt_n']) && is_numeric($j['prompt_n'])) $pt = (int)$j['prompt_n'];
  if ($ct === null && isset($j['predicted_n']) && is_numeric($j['predicted_n'])) $ct = (int)$j['predicted_n'];
  if ($tt === null && $pt !== null && $ct !== null) $tt = $pt + $ct;

  // Normalize timings into tok/s
  $promptTps = null; $genTps = null;
  if (is_array($tim)) {
    if (isset($tim['prompt_per_second']) && is_numeric($tim['prompt_per_second'])) {
      $promptTps = (float)$tim['prompt_per_second'];
    } elseif (isset($tim['prompt_n'], $tim['prompt_ms']) && is_numeric($tim['prompt_n']) && is_numeric($tim['prompt_ms']) && (float)$tim['prompt_ms'] > 0) {
      $promptTps = ((float)$tim['prompt_n']) / (((float)$tim['prompt_ms']) / 1000.0);
    }

    if (isset($tim['predicted_per_second']) && is_numeric($tim['predicted_per_second'])) {
      $genTps = (float)$tim['predicted_per_second'];
    } elseif (isset($tim['predicted_n'], $tim['predicted_ms']) && is_numeric($tim['predicted_n']) && is_numeric($tim['predicted_ms']) && (float)$tim['predicted_ms'] > 0) {
      $genTps = ((float)$tim['predicted_n']) / (((float)$tim['predicted_ms']) / 1000.0);
    }

    // If usage didn't include counts, llama.cpp timings can.
    if ($pt === null && isset($tim['prompt_n']) && is_numeric($tim['prompt_n'])) $pt = (int)$tim['prompt_n'];
    if ($ct === null && isset($tim['predicted_n']) && is_numeric($tim['predicted_n'])) $ct = (int)$tim['predicted_n'];
    if ($tt === null && $pt !== null && $ct !== null) $tt = $pt + $ct;
  }

  if ($promptTps === null && $genTps === null && $pt === null && $ct === null && $tt === null) return null;

  $out = ['type' => 'stats'];
  if ($promptTps !== null) $out['prompt_tps'] = $promptTps;
  if ($genTps !== null) $out['gen_tps'] = $genTps;
  if ($pt !== null) $out['prompt_tokens'] = $pt;
  if ($ct !== null) $out['completion_tokens'] = $ct;
  if ($tt !== null) $out['total_tokens'] = $tt;

  return $out;
}

/**
 * Streaming-safe splitter for inline <think>...</think> blocks.
 * Returns ['content'=>string,'reasoning'=>string]. Keeps state across calls.
 */
function llc_split_think_stream(string $chunk, bool &$inThink, string &$carry): array {
  $s = $carry . $chunk;
  $carry = '';
  $outC = '';
  $outR = '';
  $i = 0;
  $n = strlen($s);

  while ($i < $n) {
    $tag = $inThink ? '</think>' : '<think>';
    $pos = strpos($s, $tag, $i);
    if ($pos !== false) {
      $text = substr($s, $i, $pos - $i);
      if ($inThink) $outR .= $text;
      else $outC .= $text;
      $i = $pos + strlen($tag);
      $inThink = !$inThink;
      continue;
    }

    // Only an actual incomplete tag prefix is ambiguous. Retaining the last
    // six/seven bytes unconditionally delayed normal text until the next chunk
    // (or the end of a potentially very long tool call). The ASCII tag prefix
    // cannot split a UTF-8 code point in a valid JSON content delta.
    $keep = min(strlen($tag) - 1, $n - $i);
    while ($keep > 0 && substr($s, -$keep) !== substr($tag, 0, $keep)) $keep--;
    $text = substr($s, $i, $n - $i - $keep);
    if ($inThink) $outR .= $text;
    else $outC .= $text;
    if ($keep > 0) $carry = substr($s, -$keep);
    break;
  }
  return ['content'=>$outC, 'reasoning'=>$outR];
}
