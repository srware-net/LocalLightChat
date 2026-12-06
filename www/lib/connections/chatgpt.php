<?php
/**
 * LocalLightChat ChatGPT-plan adapter.
 *
 * Local loopback callback is handled by nginx on 127.0.0.1:1455. Remote
 * browser installations continue using the manual callback URL fallback.
 * No locally installed helper or undocumented ChatGPT endpoint is required.
 */
declare(strict_types=1);

const LLC_CGPT_AUTH = 'https://auth.openai.com/api/accounts';
const LLC_CGPT_RESOURCE = 'https://api.openai.com/v1';

function llc_cgpt_enabled(): bool {
  return defined('LLC_ENABLE_CHATGPT_PLAN_CONNECTION') ? (bool)LLC_ENABLE_CHATGPT_PLAN_CONNECTION : true;
}
// Debug only: callers supply fixed stages, counts, booleans and local connection IDs.
// Never log OAuth URLs, headers, token bodies, state, nonce, PKCE or identity claims.
function llc_cgpt_debug_on(): bool {
  return function_exists('llc_dbg_enabled') && llc_dbg_enabled() && defined('LLC_DEBUG_LOG') && (bool)LLC_DEBUG_LOG;
}
function llc_cgpt_debug(string $event, array $fields=[]): void {
  if (!llc_cgpt_debug_on()) return;
  static $requestId=null;
  $requestId ??= bin2hex(random_bytes(8));
  llc_dbg_log('chatgpt.'.$event,['request_id'=>$requestId]+$fields);
}
function llc_cgpt_debug_id(string $id): string {
  return preg_match('/^chatgpt_[a-f0-9]{24}$/D',$id) ? $id : ($id===''?'':'other');
}
function llc_cgpt_debug_failure(Throwable $e): array {
  // Match known *local* messages; never persist exception text or remote error descriptions.
  $message=$e->getMessage();
  $reason=match ($message) {
    'ChatGPT connections disabled by administrator'=>'feature_disabled',
    'ChatGPT credentials missing; please reconnect'=>'credentials_missing',
    'ChatGPT authorization expired or revoked. Sign in again in Connections.'=>'reconnect_required',
    'Invalid ChatGPT refresh response'=>'invalid_refresh_response',
    'ChatGPT refresh not yet permitted; try again shortly'=>'refresh_too_early',
    'ChatGPT credentials encryption key not readable'=>'encryption_key_unreadable',
    'Invalid ChatGPT encryption key'=>'encryption_key_invalid',
    'Unable to decrypt ChatGPT credentials'=>'decrypt_failed',
    'Unknown ChatGPT credential format','ChatGPT credential data corrupted'=>'credential_format_invalid',
    'ChatGPT connections must be personal'=>'not_personal',
    'PHP cURL is required for ChatGPT connections.'=>'curl_missing',
    'Invalid ChatGPT JSON response'=>'invalid_json',
    'Sign-in expired. Start again in Connections.'=>'attempt_expired',
    'This callback belongs to a different LocalLightChat session'=>'session_mismatch',
    'The initiating LocalLightChat session has expired','Your session is no longer valid'=>'session_expired',
    'Unexpected callback port'=>'callback_port_mismatch',
    'Invalid OAuth state'=>'invalid_state',
    'This sign-in attempt was already processed','This sign-in is already being completed'=>'attempt_already_processed',
    'OAuth callback is missing its code or issued client_id'=>'callback_fields_missing',
    'ChatGPT plan usage was not approved'=>'scopes_missing',
    'ID token signature verification failed'=>'signature_invalid',
    'ID token claims invalid','ID token nonce mismatch','Invalid OpenID ID token','Unexpected ID token format'=>'identity_invalid',
    'OIDC issuer mismatch','Unexpected JWKS endpoint'=>'oidc_invalid',
    'Connection ID collision'=>'connection_id_collision',
    'There is no active transaction'=>'transaction_not_active',
    default=>($e instanceof PDOException?'database_error':(preg_match('/^ChatGPT (?:Responses )?HTTP (\d{3}|\?)/',$message)?'http_error':'other'))
  };
  return ['exception'=>get_class($e),'reason'=>$reason];
}
function llc_cgpt_debug_http_error($j): string {
  if (!is_array($j)) return 'non_json';
  $err=$j['error']??null;
  $code=is_array($err)?($err['code']??$err['type']??''):$err;
  return is_string($code) && in_array($code,['invalid_grant','invalid_client','invalid_request','invalid_token','unauthorized_client','access_denied','insufficient_scope','unsupported_grant_type','rate_limit_exceeded','insufficient_quota','authentication_error','permission_denied','server_error','temporarily_unavailable'],true) ? $code : 'other';
}
function llc_cgpt_debug_inventory(PDO $db,array $u,array $visible,string $stage): void {
  if (!llc_cgpt_debug_on()) return;
  try {
    $uid=(string)($u['id']??'');
    $st=$db->prepare("SELECT c.id,c.enabled,CASE WHEN g.connection_id IS NULL THEN 0 ELSE 1 END AS has_credentials,g.updated_at AS credential_updated_at,g.reconnect_required FROM connections c LEFT JOIN chatgpt_credentials g ON g.connection_id=c.id AND g.user_id=c.user_id WHERE c.user_id=? AND c.connection_type='chatgpt'");
    $st->execute([$uid]);
    $ids=array_fill_keys(array_map(static fn($c)=>(string)$c['id'],$visible),true);
    $rows=[];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $rows[]=['connection_id'=>llc_cgpt_debug_id((string)$r['id']),'enabled'=>(bool)$r['enabled'],
        'credentials_present'=>(bool)$r['has_credentials'],'reconnect_required'=>(bool)($r['reconnect_required']??false),'credentials_updated_at'=>(int)($r['credential_updated_at']??0),'visible'=>isset($ids[$r['id']])];
    }
    llc_cgpt_debug('connection_inventory',['stage'=>$stage,'feature_enabled'=>llc_cgpt_enabled(),'can_manage_own'=>llc_can_manage_own_connections($db,$u),'superadmin'=>llc_is_superadmin_user($u),'stored_count'=>count($rows),'connections'=>$rows]);
  } catch (Throwable $e) { llc_cgpt_debug('inventory_error',['stage'=>$stage]+llc_cgpt_debug_failure($e)); }
}
function llc_cgpt_debug_model_counts(array $models): array {
  $counts=[];
  foreach ($models as $m) {
    if (!is_array($m)) continue;
    $id=llc_cgpt_debug_id((string)($m['connection_id']??''));
    if (str_starts_with($id,'chatgpt_')) $counts[$id]=($counts[$id]??0)+1;
  }
  return $counts;
}
function llc_cgpt_is(array $conn): bool { return ($conn['connection_type'] ?? 'openai_compatible') === 'chatgpt'; }
function llc_cgpt_b64(string $input): string { return rtrim(strtr(base64_encode($input), '+/', '-_'), '='); }
function llc_cgpt_unb64(string $input): string { return (string)base64_decode(strtr($input, '-_', '+/'), true); }
final class LLCChatGPTReconnectRequired extends RuntimeException {
  public function __construct() { parent::__construct('ChatGPT authorization expired or revoked. Sign in again in Connections.'); }
}
function llc_cgpt_http(string $url, array $headers = [], ?array $post = null): array {
  $endpoint=match ($url) {
    LLC_CGPT_AUTH.'/oauth/token'=>'oauth_token', LLC_CGPT_RESOURCE.'/models'=>'models',
    'https://auth.openai.com/.well-known/openid-configuration'=>'oidc_discovery', default=>'oidc_jwks'
  };
  $operation=$endpoint==='oauth_token' ? (($post['grant_type']??'')==='refresh_token'?'refresh_token':'authorization_code') : 'get';
  $started=microtime(true);
  llc_cgpt_debug('http_start',['endpoint'=>$endpoint,'operation'=>$operation]);
  if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for ChatGPT connections.');
  $ch = curl_init($url);
  $opts = [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>45,
    CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json'], $headers)];
  if ($post !== null) {
    $opts[CURLOPT_POST] = true;
    $opts[CURLOPT_POSTFIELDS] = http_build_query($post, '', '&', PHP_QUERY_RFC3986);
    $opts[CURLOPT_HTTPHEADER] = array_merge($opts[CURLOPT_HTTPHEADER], ['Content-Type: application/x-www-form-urlencoded']);
  }
  curl_setopt_array($ch, $opts);
  $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $error = curl_error($ch); $errno=curl_errno($ch); curl_close($ch);
  $decoded=json_decode((string)$body,true);
  $success=$body!==false && $code>=200 && $code<300;
  llc_cgpt_debug('http_result',['endpoint'=>$endpoint,'operation'=>$operation,'http_status'=>$code,'curl_errno'=>$errno,
    'duration_ms'=>(int)round((microtime(true)-$started)*1000),'response_bytes'=>strlen((string)$body),'json_object'=>is_array($decoded),
    'error_kind'=>$success?null:llc_cgpt_debug_http_error($decoded)]);
  if ($body === false || $code < 200 || $code >= 300) {
    if ($operation==='refresh_token' && in_array($code,[400,401],true) && llc_cgpt_debug_http_error($decoded)==='invalid_grant') throw new LLCChatGPTReconnectRequired();
    $j = $decoded;
    $reason = is_array($j) ? (string)($j['error_description'] ?? $j['error']['message'] ?? $j['error'] ?? '') : '';
    throw new RuntimeException('ChatGPT HTTP '.($code ?: '?').': '.($reason ?: ($error ?: 'Request failed')));
  }
  $j = $decoded;
  if (!is_array($j)) throw new RuntimeException('Invalid ChatGPT JSON response');
  return $j;
}
function llc_cgpt_asn1_length(int $n): string {
  if ($n < 128) return chr($n);
  $raw = ltrim(pack('N', $n), "\x00"); return chr(0x80 | strlen($raw)) . $raw;
}
function llc_cgpt_asn1_int(string $raw): string {
  $raw = ltrim($raw, "\x00");
  if ($raw === '' || (ord($raw[0]) & 0x80)) $raw = "\x00" . $raw;
  return "\x02" . llc_cgpt_asn1_length(strlen($raw)) . $raw;
}
function llc_cgpt_verified_identity(string $idToken, string $clientId, ?string $nonce = null): array {
  $parts = explode('.', $idToken);
  if (count($parts) !== 3) throw new RuntimeException('Invalid OpenID ID token');
  $header = json_decode(llc_cgpt_unb64($parts[0]), true);
  $claims = json_decode(llc_cgpt_unb64($parts[1]), true);
  if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256') throw new RuntimeException('Unexpected ID token format');
  $discovery = llc_cgpt_http('https://auth.openai.com/.well-known/openid-configuration');
  if (($discovery['issuer'] ?? '') !== 'https://auth.openai.com') throw new RuntimeException('OIDC issuer mismatch');
  $jwksUrl = (string)($discovery['jwks_uri'] ?? '');
  if ($jwksUrl === '' || !str_starts_with($jwksUrl, 'https://auth.openai.com/')) throw new RuntimeException('Unexpected JWKS endpoint');
  $jwks = llc_cgpt_http($jwksUrl);
  $verified = false;
  foreach (($jwks['keys'] ?? []) as $k) {
    if (!is_array($k) || ($k['kid'] ?? '') !== ($header['kid'] ?? '') || ($k['kty'] ?? '') !== 'RSA') continue;
    $n = llc_cgpt_unb64((string)($k['n'] ?? ''));
    $e = llc_cgpt_unb64((string)($k['e'] ?? ''));
    if ($n === '' || $e === '') continue;
    $seq = llc_cgpt_asn1_int($n) . llc_cgpt_asn1_int($e);
    $rsa = "\x30" . llc_cgpt_asn1_length(strlen($seq)) . $seq;
    $keyInfo = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $bits = "\x03" . llc_cgpt_asn1_length(strlen($rsa)+1) . "\x00" . $rsa;
    $der = "\x30" . llc_cgpt_asn1_length(strlen($keyInfo.$bits)) . $keyInfo.$bits;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    if (openssl_verify($parts[0].'.'.$parts[1], llc_cgpt_unb64($parts[2]), $pem, OPENSSL_ALGO_SHA256) === 1) $verified = true;
    break;
  }
  if (!$verified) throw new RuntimeException('ID token signature verification failed');
  $aud = $claims['aud'] ?? null;
  if (($claims['iss'] ?? '') !== 'https://auth.openai.com' || !(is_string($aud) ? hash_equals($clientId, $aud) : (is_array($aud) && in_array($clientId, $aud, true))) ||
      (int)($claims['exp'] ?? 0) <= time() || (int)($claims['iat'] ?? 0) > time()+120 || !is_string($claims['sub'] ?? null) || $claims['sub'] === '') throw new RuntimeException('ID token claims invalid');
  if ($nonce !== null && !hash_equals($nonce, (string)($claims['nonce'] ?? ''))) throw new RuntimeException('ID token nonce mismatch');
  return $claims;
}
function llc_cgpt_profile_validate(array $profile): array {
  foreach (['client_id','access_token','refresh_token','id_token'] as $key) {
    if (!is_string($profile[$key] ?? null) || trim($profile[$key]) === '') throw new RuntimeException('Missing credential field: '.$key);
  }
  $cid = (string)$profile['client_id'];
  if (!preg_match('/^oaiapp_[A-Za-z0-9_-]+$/', $cid)) throw new RuntimeException('Invalid issued OAuth client ID');
  $claims = llc_cgpt_verified_identity((string)$profile['id_token'], $cid);
  if (isset($profile['subject']) && $profile['subject'] !== $claims['sub']) throw new RuntimeException('Profile account mismatch');
  $scopes = $profile['scopes'] ?? [];
  if (is_string($scopes)) $scopes = preg_split('/\s+/', trim($scopes));
  if (!is_array($scopes) || !in_array('chatgpt.tokens.use.direct', $scopes, true) || !in_array('resource.invoke', $scopes, true)) {
    throw new RuntimeException('ChatGPT plan usage was not approved');
  }
  $profile['subject'] = $claims['sub'];
  $profile['email'] = (string)($claims['email'] ?? $profile['email'] ?? '');
  $profile['scopes'] = $scopes;
  return $profile;
}
/** Store encryption key separately from the database, in a PHP file that emits no content. */
function llc_cgpt_secret_key(): string {
  $directory=dirname(__DIR__,2).'/data';
  if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) throw new RuntimeException('Cannot create protected data directory');
  $file=$directory.'/chatgpt-secret.php';
  if (!is_file($file)) {
    $generated='<?php exit; /*'.base64_encode(random_bytes(32)).'*/';
    $fh=@fopen($file,'x');
    if ($fh) { fwrite($fh,$generated); fclose($fh); @chmod($file,0600); }
  }
  $raw=@file_get_contents($file);
  if (!is_string($raw) || !preg_match('~/\*([A-Za-z0-9+/=]+)\*/~',$raw,$m)) throw new RuntimeException('ChatGPT credentials encryption key not readable');
  $key=base64_decode($m[1],true);
  if (!is_string($key) || strlen($key)!==32) throw new RuntimeException('Invalid ChatGPT encryption key');
  return $key;
}
function llc_cgpt_encrypt(array $profile): string {
  $nonce=random_bytes(12); $tag='';
  $cipher=openssl_encrypt(json_encode($profile,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),'aes-256-gcm',llc_cgpt_secret_key(),OPENSSL_RAW_DATA,$nonce,$tag);
  if ($cipher===false) throw new RuntimeException('ChatGPT credential encryption failed');
  return 'gcm1:'.base64_encode($nonce.$tag.$cipher);
}
function llc_cgpt_decrypt(string $serialized): array {
  if (!str_starts_with($serialized,'gcm1:')) throw new RuntimeException('Unknown ChatGPT credential format');
  $data=base64_decode(substr($serialized,5),true);
  if (!is_string($data) || strlen($data)<29) throw new RuntimeException('ChatGPT credential data corrupted');
  $plain=openssl_decrypt(substr($data,28),'aes-256-gcm',llc_cgpt_secret_key(),OPENSSL_RAW_DATA,substr($data,0,12),substr($data,12,16));
  $p=is_string($plain)?json_decode($plain,true):null;
  if (!is_array($p)) throw new RuntimeException('Unable to decrypt ChatGPT credentials');
  return $p;
}
// The SQL transaction is managed entirely through SQL, not PDO's transaction API.
// Track ownership explicitly: PDO::inTransaction() may be false after BEGIN IMMEDIATE.
function llc_cgpt_token(PDO $db, string $uid, string $connId): string {
  if (!llc_cgpt_enabled()) throw new RuntimeException('ChatGPT connections disabled by administrator');
  $diag=['connection_id'=>llc_cgpt_debug_id($connId)];
  $read=static function() use ($db,$uid,$connId): ?array {
    $st=$db->prepare('SELECT credentials_json,reconnect_required FROM chatgpt_credentials WHERE user_id=? AND connection_id=? LIMIT 1');
    $st->execute([$uid,$connId]); $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row) return null;
    if ((int)$row['reconnect_required']===1) throw new LLCChatGPTReconnectRequired();
    return llc_cgpt_decrypt((string)$row['credentials_json']);
  };
  llc_cgpt_debug('credential_lookup',$diag);
  try { $p=$read(); }
  catch (Throwable $e) { llc_cgpt_debug('credential_lookup_failed',$diag+llc_cgpt_debug_failure($e)); throw $e; }
  llc_cgpt_debug('credential_lookup_result',$diag+['present'=>is_array($p)]);
  if (!is_array($p)) throw new RuntimeException('ChatGPT credentials missing; please reconnect');
  llc_cgpt_debug('credential_status',$diag+['expires_in_seconds'=>(int)($p['expires_at']??0)-time(),
    'refresh_not_before_seconds'=>max(0,(int)($p['earliest_refresh_at']??0)-time()),
    'has_access_token'=>!empty($p['access_token']),'has_refresh_token'=>!empty($p['refresh_token'])]);
  if ((int)($p['expires_at']??0)>time()+90 && !empty($p['access_token'])) { llc_cgpt_debug('token_reused',$diag); return (string)$p['access_token']; }
  $stage='begin_immediate'; $owns=false;
  llc_cgpt_debug('refresh_start',$diag);
  try {
    $db->exec('BEGIN IMMEDIATE'); $owns=true;
    $stage='reread_credentials';
    llc_cgpt_debug('refresh_lock_acquired',$diag+['sql_transaction_active'=>true,'pdo_in_transaction'=>$db->inTransaction()]);
    $p=$read(); // Never refresh a deleted, revoked or superseded credential from the initial read.
    if (!is_array($p)) throw new RuntimeException('ChatGPT credentials missing; please reconnect');
    $notBefore=(int)($p['earliest_refresh_at']??0);
    if (!empty($p['access_token']) && ((int)($p['expires_at']??0)>time()+90 || ($notBefore>time() && (int)($p['expires_at']??0)>time()))) {
      $stage='commit_reuse'; $db->exec('COMMIT'); $owns=false;
      llc_cgpt_debug('refresh_reused_concurrent',$diag); return (string)$p['access_token'];
    }
    if ($notBefore>time()) { llc_cgpt_debug('refresh_deferred',$diag+['wait_seconds'=>$notBefore-time()]); throw new RuntimeException('ChatGPT refresh not yet permitted; try again shortly'); }
    $stage='token_exchange';
    try {
      $res=llc_cgpt_http(LLC_CGPT_AUTH.'/oauth/token',[],[
        'grant_type'=>'refresh_token','refresh_token'=>(string)$p['refresh_token'],
        'client_id'=>(string)$p['client_id'],'resource'=>LLC_CGPT_RESOURCE
      ]);
    } catch (LLCChatGPTReconnectRequired $e) {
      $stage='mark_reconnect_required';
      $up=$db->prepare('UPDATE chatgpt_credentials SET reconnect_required=1 WHERE user_id=? AND connection_id=?');
      $up->execute([$uid,$connId]);
      if ($up->rowCount()!==1) throw new RuntimeException('ChatGPT credentials missing; please reconnect');
      $db->exec('COMMIT'); $owns=false;
      llc_cgpt_debug('reconnect_required',$diag+['reason'=>'invalid_grant','committed'=>true]); throw $e;
    }
    $stage='validate_refresh_response';
    if (!is_string($res['access_token']??null) || trim($res['access_token'])==='' ||
        (array_key_exists('refresh_token',$res) && (!is_string($res['refresh_token']) || trim($res['refresh_token'])===''))) throw new RuntimeException('Invalid ChatGPT refresh response');
    $rotated=isset($res['refresh_token']) && !hash_equals((string)$p['refresh_token'],$res['refresh_token']);
    llc_cgpt_debug('refresh_response',$diag+['has_access_token'=>true,'has_refresh_token'=>isset($res['refresh_token']),'has_id_token'=>!empty($res['id_token']),'refresh_token_rotated'=>$rotated]);
    $stage='store_credentials';
    $p['access_token']=$res['access_token'];
    $p['refresh_token']=$res['refresh_token']??$p['refresh_token'];
    $p['expires_at']=time()+max(60,(int)($res['expires_in']??3600));
    $p['earliest_refresh_at']=(int)($res['earliest_refresh_at']??0);
    if (isset($res['scope'])) $p['scopes']=preg_split('/\s+/',trim((string)$res['scope']));
    if (isset($res['id_token'])) $p['id_token']=(string)$res['id_token'];
    $up=$db->prepare('UPDATE chatgpt_credentials SET credentials_json=?,updated_at=?,reconnect_required=0 WHERE user_id=? AND connection_id=?');
    $up->execute([llc_cgpt_encrypt($p),time(),$uid,$connId]);
    if ($up->rowCount()!==1) throw new RuntimeException('ChatGPT credentials missing; please reconnect');
    llc_cgpt_debug('refresh_credentials_stored',$diag+['refresh_token_rotated'=>$rotated]);
    $stage='commit_credentials';
    // Retry only the local commit on transient SQLite locks; never repeat the remote exchange.
    if (function_exists('llc_db_retry_busy')) llc_db_retry_busy(static fn()=>$db->exec('COMMIT'));
    else $db->exec('COMMIT');
    $owns=false;
    llc_cgpt_debug('refresh_completed',$diag+['expires_in_seconds'=>$p['expires_at']-time(),'refresh_token_rotated'=>$rotated,'committed'=>true]);
    return $p['access_token'];
  } catch (Throwable $e) {
    llc_cgpt_debug('refresh_failed',$diag+['stage'=>$stage,'sql_transaction_active'=>$owns,'pdo_in_transaction'=>$db->inTransaction()]+llc_cgpt_debug_failure($e));
    if ($owns) {
      try { $db->exec('ROLLBACK'); llc_cgpt_debug('refresh_rolled_back',$diag); }
      catch (Throwable $rollback) { llc_cgpt_debug('refresh_rollback_failed',$diag+llc_cgpt_debug_failure($rollback)); }
    }
    throw $e;
  }
}
function llc_cgpt_profile_from_conn(array $conn): array {
  if (!llc_cgpt_is($conn)) throw new RuntimeException('Not a ChatGPT connection');
  $db = llc_db();
  $uid = (string)($conn['user_id'] ?? '');
  if ($uid === '') throw new RuntimeException('ChatGPT connections must be personal');
  return ['token'=>llc_cgpt_token($db,$uid,(string)$conn['id'])];
}
function llc_cgpt_models(array $conn): array {
  $token = llc_cgpt_profile_from_conn($conn)['token'];
  $j = llc_cgpt_http(LLC_CGPT_RESOURCE.'/models', ['Authorization: Bearer '.$token]);
  if (!is_array($j['models']??null)) {
    llc_cgpt_debug('models_schema_invalid',['connection_id'=>llc_cgpt_debug_id((string)$conn['id']),'data_array'=>is_array($j['data']??null)]);
    throw new RuntimeException('Unexpected ChatGPT models response');
  }
  $out = []; $notListed=0; $invalid=0; $missingSlug=0;
  $diag=['connection_id'=>llc_cgpt_debug_id((string)$conn['id'])];
  foreach (($j['models'] ?? []) as $model) {
    if (!is_array($model)) { ++$invalid; continue; }
    if (($model['visibility'] ?? '') !== 'list') { ++$notListed; continue; }
    $id = (string)($model['slug'] ?? ''); if ($id === '') { ++$missingSlug; continue; }
    $out[] = [
      'key'=>(string)$conn['id'].'::'.$id, 'id'=>$id,
      'label'=>(string)($conn['prefix'] ? $conn['prefix'].'.' : '').(string)($model['display_name'] ?? $id),
      'connection_id'=>(string)$conn['id'], 'connection_label'=>(string)$conn['label'],
      'connection_prefix'=>(string)($conn['prefix'] ?? ''),
      'capabilities'=>['image'=>null,'input_modalities'=>[],'source'=>'chatgpt'],
      'backend'=>null,'context_window'=>null,'management'=>null,
    ];
  }
  llc_cgpt_debug('models_parsed',$diag+['models_array'=>is_array($j['models']??null),'data_array'=>is_array($j['data']??null),
    'models_received'=>is_array($j['models']??null)?count($j['models']):0,'data_received'=>is_array($j['data']??null)?count($j['data']):0,
    'invalid_entries'=>$invalid,'visibility_filtered'=>$notListed,'missing_slug'=>$missingSlug,'models_visible'=>count($out)]);
  return $out;
}
function llc_cgpt_input(array $messages): array {
  $input=[];
  foreach ($messages as $m) {
    if (!is_array($m)) continue;
    $role=(string)($m['role']??'user'); $content=$m['content']??'';
    if ($role === 'tool') {
      $input[]=['type'=>'function_call_output','call_id'=>(string)($m['tool_call_id']??''),'output'=>is_string($content)?$content:json_encode($content)];
      continue;
    }
    if ($role==='assistant' && !empty($m['tool_calls']) && is_array($m['tool_calls'])) {
      if ($content !== '' && $content !== null) $input[]=['role'=>'assistant','content'=>$content];
      foreach ($m['tool_calls'] as $tc) {
        $fn=$tc['function']??[];
        $input[]=['type'=>'function_call','call_id'=>(string)($tc['id']??''),'name'=>(string)($fn['name']??''),'arguments'=>(string)($fn['arguments']??'{}')];
      }
      continue;
    }
    if (!in_array($role,['system','developer','user','assistant'],true)) continue;
    // Keep message arrays for image input; map Chat Completions image_url syntax.
    if (is_array($content)) {
      $parts=[];
      foreach ($content as $part) {
        if (!is_array($part)) continue;
        if (($part['type']??'')==='text') $parts[]=['type'=> $role==='assistant'?'output_text':'input_text', 'text'=>(string)($part['text']??'')];
        elseif (($part['type']??'')==='image_url') {
          $url=$part['image_url']['url']??null;
          if (is_string($url)) $parts[]=['type'=>'input_image','image_url'=>$url];
        }
      }
      $content=$parts;
    }
    // ChatGPT-plan Responses rejects system input messages. Use developer.
    $input[]=['role'=>($role==='system'?'developer':$role),'content'=>$content];
  }
  return $input;
}
function llc_cgpt_request_payload(array $payload): array {
  $r=['model'=>(string)($payload['model']??''),'input'=>llc_cgpt_input($payload['messages']??[]),'stream'=>true,'store'=>false];
  if (isset($payload['tools']) && is_array($payload['tools']) && $payload['tools']) {
    $functions=[];
    foreach ($payload['tools'] as $t) {
      $f=$t['function']??[]; if (($t['type']??'')!=='function' || empty($f['name'])) continue;
      $functions[]=['type'=>'function','name'=>(string)$f['name'],
        'description'=>(string)($f['description']??''),
        'parameters'=>is_array($f['parameters']??null)?$f['parameters']:['type'=>'object','properties'=>new stdClass()],
        'strict'=>false];
    }
    // The ChatGPT-plan preview permits client-side tools using developer
    // additional_tools input items. Preserve original tool names for the agent.
    if ($functions) $r['input'][]=['type'=>'additional_tools','role'=>'developer','tools'=>$functions];
  }
  if (isset($payload['reasoning_effort'])) $r['reasoning']=['effort'=>(string)$payload['reasoning_effort']];
  if (is_array($payload['reasoning']??null)) $r['reasoning']=$payload['reasoning'];
  return $r;
}
/** Stream each Responses event to a callback; caller translates to LocalLightChat SSE. */
function llc_cgpt_run(array $conn, array $payload, callable $onEvent): void {
  $diag=['connection_id'=>llc_cgpt_debug_id((string)$conn['id'])];
  llc_cgpt_debug('responses_start',$diag);
  $started=microtime(true);
  $token = llc_cgpt_profile_from_conn($conn)['token'];
  $req = llc_cgpt_request_payload($payload);
  $ch = curl_init(LLC_CGPT_RESOURCE.'/responses');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>false,CURLOPT_TIMEOUT=>0,CURLOPT_CONNECTTIMEOUT=>20,
    CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json','Accept: text/event-stream'],
    CURLOPT_POSTFIELDS=>json_encode($req,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
  $buffer=''; $errorBody=''; $status=0;
  curl_setopt($ch,CURLOPT_WRITEFUNCTION, static function($ch,string $bytes) use (&$buffer,&$errorBody,$onEvent): int {
    $errorBody.=strlen($errorBody)<4096?substr($bytes,0,4096-strlen($errorBody)):'';
    $buffer.=$bytes;
    while (preg_match('/\r?\n\r?\n/', $buffer, $delim, PREG_OFFSET_CAPTURE)) {
      $idx=$delim[0][1]; $width=strlen($delim[0][0]);
      $frame=substr($buffer,0,$idx); $buffer=substr($buffer,$idx+$width);
      $frame=str_replace("\r\n","\n",$frame);
      foreach (explode("\n",$frame) as $line) {
        if (!str_starts_with($line,'data:')) continue;
        $j=json_decode(trim(substr($line,5)),true);
        if (is_array($j)) $onEvent($j);
      }
    }
    return strlen($bytes);
  });
  try {
    $ok=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $error=curl_error($ch); $errno=curl_errno($ch);
  } catch (Throwable $e) {
    llc_cgpt_debug('responses_failed',$diag+llc_cgpt_debug_failure($e)); throw $e;
  } finally { curl_close($ch); }
  llc_cgpt_debug('responses_http_result',$diag+['http_status'=>$status,'curl_errno'=>$errno,'duration_ms'=>(int)round((microtime(true)-$started)*1000),'ok'=>$ok!==false && $status>=200 && $status<300]);
  if ($ok===false || $status<200 || $status>=300) throw new RuntimeException('ChatGPT Responses HTTP '.$status.': '.substr($error ?: $errorBody,0,600));
}
/** Used by both normal chat and the existing tool-agent loop. */
function llc_cgpt_completion(array $conn, array $payload, ?callable $emitText=null): array {
  $content=''; $calls=[]; $usage=[]; $completed=false;
  llc_cgpt_run($conn,$payload,static function(array $ev) use (&$content,&$calls,&$usage,&$completed,$emitText): void {
    $type=(string)($ev['type']??'');
    if ($type==='response.output_text.delta') {
      $s=(string)($ev['delta']??''); $content.=$s;
      if ($emitText && $s!=='') $emitText($s);
    } elseif ($type==='response.output_item.added' || $type==='response.output_item.done') {
      $item=$ev['item']??[];
      if (($item['type']??'')==='function_call') {
        $ix=(int)($ev['output_index']??count($calls));
        $calls[$ix]=['id'=>(string)($item['call_id']??''),'type'=>'function','function'=>['name'=>(string)($item['name']??''),'arguments'=>(string)($item['arguments']??'')]];
      }
    } elseif ($type==='response.function_call_arguments.delta') {
      $ix=(int)($ev['output_index']??0);
      if (!isset($calls[$ix])) $calls[$ix]=['id'=>'','type'=>'function','function'=>['name'=>'','arguments'=>'']];
      $calls[$ix]['function']['arguments'].=(string)($ev['delta']??'');
    } elseif ($type==='response.completed') {
      $completed=true;
      $usage = is_array($ev['response']['usage']??null) ? $ev['response']['usage'] : [];
      // output items are authoritative; avoid lost tokens in incremental events.
      foreach (($ev['response']['output']??[]) as $ix=>$item) {
        if (!is_array($item)) continue;
        if (($item['type']??'')==='function_call') {
          $calls[$ix]=['id'=>(string)($item['call_id']??''),'type'=>'function','function'=>['name'=>(string)($item['name']??''),'arguments'=>(string)($item['arguments']??'')]];
        }
      }
    } elseif (in_array($type,['response.failed','response.incomplete','error'],true)) {
      throw new RuntimeException((string)($ev['response']['error']['message']??$ev['message']??'ChatGPT response failed'));
    }
  });
  if (!$completed) throw new RuntimeException('ChatGPT stream ended before response.completed');
  ksort($calls); $message=['role'=>'assistant','content'=>$content];
  if ($calls) $message['tool_calls']=array_values($calls);
  return ['choices'=>[['message'=>$message,'finish_reason'=>$calls?'tool_calls':'stop']], 'usage'=>[
    'prompt_tokens'=>(int)($usage['input_tokens']??0),'completion_tokens'=>(int)($usage['output_tokens']??0),
    'total_tokens'=>(int)($usage['total_tokens']??(($usage['input_tokens']??0)+($usage['output_tokens']??0)))]];
}
function llc_cgpt_chat_stream(array $conn, array $payload): void {
  try {
    $r=llc_cgpt_completion($conn,$payload,static function(string $delta): void {llc_sse_send(['type'=>'content','delta'=>$delta]);});
    $u=$r['usage']; llc_sse_send(['type'=>'stats','prompt_tokens'=>$u['prompt_tokens'],'completion_tokens'=>$u['completion_tokens'],'total_tokens'=>$u['total_tokens']]);
    llc_sse_send(['type'=>'done']);
  } catch (Throwable $e) { llc_sse_send(['type'=>'error','error'=>$e->getMessage()]); llc_sse_send(['type'=>'done']); }
}
function llc_cgpt_tool_turn(array $conn,array $payload,string $previousVisible=''): array {
  $visible='';
  $r=llc_cgpt_completion($conn,$payload,static function(string $s) use (&$visible,$previousVisible): void {
    if ($visible==='' && $previousVisible!=='') $s="\n\n".$s;
    $visible.=$s; llc_sse_send(['type'=>'content','delta'=>$s]);
  });
  $msg=$r['choices'][0]['message'];
  return ['message'=>$msg,'finish_reason'=>$r['choices'][0]['finish_reason'],'stats'=>[
    'type'=>'stats','prompt_tokens'=>$r['usage']['prompt_tokens'],'completion_tokens'=>$r['usage']['completion_tokens'],
    'total_tokens'=>$r['usage']['total_tokens']],'done_marker'=>true,'visible_content'=>$visible,
    'reasoning_content'=>'','tool_activity_ids'=>[],'completion_tokens_estimate'=>$r['usage']['completion_tokens']];
}

/** Browser-only OAuth preparation. OpenAI OSS clients require a 127.0.0.1 redirect.
 * Remote web clients cannot receive this callback, so the user completes the
 * browser flow by pasting the resulting callback URL into the UI. No local CLI.
 */
/** Local installations can receive the redirect on the dedicated nginx loopback port. */
function llc_cgpt_callback_port(): int {
  $port = defined('LLC_CHATGPT_CALLBACK_PORT') ? (int)LLC_CHATGPT_CALLBACK_PORT : 1455;
  if ($port < 1024 || $port > 65535) throw new RuntimeException('Invalid LLC_CHATGPT_CALLBACK_PORT');
  return $port;
}
function llc_cgpt_local_browser(): bool {
  $remote=(string)($_SERVER['REMOTE_ADDR']??'');
  $host=(string)($_SERVER['HTTP_HOST']??'');
  return in_array($remote,['127.0.0.1','::1'],true)
    && (bool)preg_match('/^(127\.0\.0\.1|localhost)(:[0-9]+)?$/i',$host);
}
function llc_cgpt_web_require(PDO $db): array {
  if (!llc_cgpt_enabled()) { llc_cgpt_debug('auth_rejected',['reason'=>'feature_disabled']); llc_json(['error'=>'ChatGPT connections disabled by administrator'],403); }
  $u=llc_require_user($db);
  if (!llc_can_manage_own_connections($db,$u) && !llc_is_superadmin_user($u)) { llc_cgpt_debug('auth_rejected',['reason'=>'own_connections_forbidden']); llc_json(['error'=>'Forbidden'],403); }
  if (!function_exists('curl_init') || !function_exists('openssl_verify')) { llc_cgpt_debug('auth_rejected',['reason'=>'missing_extension','curl'=>function_exists('curl_init'),'openssl'=>function_exists('openssl_verify')]); llc_json(['error'=>'PHP cURL and OpenSSL are required'],503); }
  return $u;
}
function llc_cgpt_host_id(PDO $db): string {
  $hostId=(string)(llc_get_global_setting($db,'chatgpt_ext_agent_host_id')??'');
  if (preg_match('/^urn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',$hostId)) return $hostId;
  $hex=bin2hex(random_bytes(16));
  $hostId='urn:uuid:'.substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-'.dechex((hexdec($hex[16])&3)|8).substr($hex,17,3).'-'.substr($hex,20,12);
  llc_set_global_setting($db,'chatgpt_ext_agent_host_id',$hostId);
  return $hostId;
}
function llc_cgpt_session_hash(): string {
  $token=$_COOKIE['llc_session']??'';
  if (!is_string($token) || strlen($token)<32) throw new RuntimeException('Your session is no longer valid');
  return hash('sha256',$token);
}
function llc_chatgpt_auth_start(): void {
  $db=llc_db(); $u=llc_cgpt_web_require($db);
  if (($_SERVER['REQUEST_METHOD']??'')!=='POST') llc_json(['error'=>'POST required'],405);
  $userId=(string)$u['id']; $sessionHash=llc_cgpt_session_hash();
  $verifier=llc_cgpt_b64(random_bytes(48));
  $state=llc_cgpt_b64(random_bytes(32));
  $nonce=llc_cgpt_b64(random_bytes(32));
  $request=llc_read_json();
  // The browser verifies the callback first. A local installation without the
  // nginx route deliberately opts into the manual URL workflow.
  $automatic=llc_cgpt_local_browser() && ($request['manual'] ?? false) !== true;
  // Fixed port for the installed localhost nginx listener, random port for remote manual fallback.
  $port=$automatic ? llc_cgpt_callback_port() : random_int(49152,65535);
  llc_cgpt_debug('auth_start',['automatic'=>$automatic,'callback_port'=>$port]);
  $redirect='http://127.0.0.1:'.$port.'/auth/callback';
  $params=[
    'client_id'=>'dynamic_agent_client','agent_name_hint'=>'LocalLightChat',
    'ext_agent_host_id'=>llc_cgpt_host_id($db),'response_type'=>'code',
    'redirect_uri'=>$redirect,'scope'=>'openid profile email offline_access resource.invoke chatgpt.tokens.use.direct',
    'resource'=>LLC_CGPT_RESOURCE,'state'=>$state,'nonce'=>$nonce,
    'code_challenge_method'=>'S256',
    'code_challenge'=>llc_cgpt_b64(hash('sha256',$verifier,true))
  ];
  $db->beginTransaction();
  try {
    $db->prepare('DELETE FROM chatgpt_auth_attempts WHERE created_at<? OR (user_id=? AND session_hash=?)')->execute([time()-600,$userId,$sessionHash]);
    $db->prepare('INSERT INTO chatgpt_auth_attempts (state_hash,user_id,session_hash,nonce,verifier,redirect_uri,created_at) VALUES (?,?,?,?,?,?,?)')
      ->execute([hash('sha256',$state),$userId,$sessionHash,$nonce,$verifier,$redirect,time()]);
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack(); throw $e;
  }
  header('Cache-Control: no-store');
  llc_cgpt_debug('auth_attempt_created',['automatic'=>$automatic,'expires_in'=>600]);
  llc_json(['ok'=>true,'authorization_url'=>LLC_CGPT_AUTH.'/authorize?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),
    'attempt'=>$state,'automatic'=>$automatic,'expires_in'=>600]);
}
/** Complete both the automatic nginx callback and the manually pasted callback with identical validation. */
function llc_cgpt_complete_callback(PDO $db, string $raw, ?array $currentUser): array {
  llc_cgpt_debug('callback_received',['mode'=>$currentUser===null?'loopback':'manual']);
  if (strlen($raw)>8192) throw new RuntimeException('Callback URL too long');
  $parts=parse_url($raw);
  if (!is_array($parts) || ($parts['scheme']??'')!=='http' || ($parts['host']??'')!=='127.0.0.1' ||
      ($parts['path']??'')!=='/auth/callback' || !isset($parts['port']) || !isset($parts['query']) ||
      isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
    throw new RuntimeException('Expected the full http://127.0.0.1:PORT/auth/callback?... URL');
  }
  parse_str($parts['query'],$query);
  $state=$query['state']??'';
  if (!is_string($state) || strlen($state)<32 || strlen($state)>200) throw new RuntimeException('Invalid OAuth state');
  $stateHash=hash('sha256',$state);
  $st=$db->prepare('SELECT * FROM chatgpt_auth_attempts WHERE state_hash=? LIMIT 1');
  $st->execute([$stateHash]); $pending=$st->fetch();
  if (!$pending || time()-(int)$pending['created_at']>600) throw new RuntimeException('Sign-in expired. Start again in Connections.');
  if ($currentUser !== null && ((string)$pending['user_id'] !== (string)$currentUser['id'] ||
      !hash_equals((string)$pending['session_hash'],llc_cgpt_session_hash()))) {
    throw new RuntimeException('This callback belongs to a different LocalLightChat session');
  }
  if ($currentUser === null) {
    // Cross-host loopback callbacks do not share localhost cookies. Require an active,
    // original session in the database; the 256-bit state is the one-time correlation secret.
    $ses=$db->prepare('SELECT 1 FROM sessions WHERE token_hash=? AND user_id=? AND expires_at>? LIMIT 1');
    $ses->execute([(string)$pending['session_hash'],(string)$pending['user_id'],time()]);
    if (!$ses->fetchColumn()) throw new RuntimeException('The initiating LocalLightChat session has expired');
  }
  if (!hash_equals((string)$pending['redirect_uri'],'http://127.0.0.1:'.$parts['port'].'/auth/callback')) throw new RuntimeException('Unexpected callback port');
  if ((string)$pending['status']!=='pending') throw new RuntimeException('This sign-in attempt was already processed');
  // Atomic claim prevents the automatic listener and manual fallback from exchanging the same code twice.
  $claim=$db->prepare("UPDATE chatgpt_auth_attempts SET status='processing' WHERE state_hash=? AND status='pending'");
  $claim->execute([$stateHash]);
  if ($claim->rowCount()!==1) throw new RuntimeException('This sign-in is already being completed');
  $stage='callback_fields';
  try {
    llc_cgpt_debug('callback_claimed');
    if (isset($query['error'])) throw new RuntimeException('ChatGPT authorization declined: '.substr((string)$query['error'],0,100));
    $code=$query['code']??''; $clientId=$query['client_id']??'';
    if (!is_string($code) || strlen($code)<12 || strlen($code)>4096 || !is_string($clientId) ||
        !preg_match('/^oaiapp_[A-Za-z0-9_-]+$/',$clientId)) throw new RuntimeException('OAuth callback is missing its code or issued client_id');
    $stage='authorization_code_exchange';
    $tokens=llc_cgpt_http(LLC_CGPT_AUTH.'/oauth/token',[],[
      'grant_type'=>'authorization_code','client_id'=>$clientId,'code'=>$code,
      'code_verifier'=>(string)$pending['verifier'],'redirect_uri'=>(string)$pending['redirect_uri'],
      'resource'=>LLC_CGPT_RESOURCE
    ]);
    $stage='verify_identity';
    $claims=llc_cgpt_verified_identity((string)($tokens['id_token']??''),$clientId,(string)$pending['nonce']);
    $scopes=preg_split('/\s+/',trim((string)($tokens['scope']??'')));
    $stage='validate_profile';
    $profile=llc_cgpt_profile_validate([
      'client_id'=>$clientId,'access_token'=>(string)($tokens['access_token']??''),
      'refresh_token'=>(string)($tokens['refresh_token']??''),'id_token'=>(string)($tokens['id_token']??''),
      'expires_at'=>time()+max(60,(int)($tokens['expires_in']??3600)),
      'earliest_refresh_at'=>(int)($tokens['earliest_refresh_at']??0),
      'subject'=>(string)$claims['sub'],'email'=>(string)($claims['email']??''),'scopes'=>$scopes
    ]);
    $stage='store_profile';
    $saved=llc_cgpt_store_profile($db,(string)$pending['user_id'],$profile);
    $stage='mark_completed';
    $db->prepare("UPDATE chatgpt_auth_attempts SET status='completed',result_label=?,completed_at=? WHERE state_hash=?")
      ->execute([(string)($saved['label']??'ChatGPT'),time(),$stateHash]);
    llc_cgpt_debug('callback_completed',['connection_id'=>llc_cgpt_debug_id((string)$saved['id'])]);
    return $saved;
  } catch (Throwable $e) {
    llc_cgpt_debug('callback_failed',['stage'=>$stage]+llc_cgpt_debug_failure($e));
    $db->prepare("UPDATE chatgpt_auth_attempts SET status='failed',result_error=?,completed_at=? WHERE state_hash=?")
      ->execute([substr($e->getMessage(),0,500),time(),$stateHash]);
    throw $e;
  }
}
function llc_chatgpt_auth_finish(): void {
  $db=llc_db(); $u=llc_cgpt_web_require($db);
  if (($_SERVER['REQUEST_METHOD']??'')!=='POST') llc_json(['error'=>'POST required'],405);
  if ((int)($_SERVER['CONTENT_LENGTH']??0)>10000) llc_json(['error'=>'Callback URL too long'],413);
  $j=llc_read_json(); $raw=trim((string)($j['callback_url']??''));
  $saved=llc_cgpt_complete_callback($db,$raw,$u);
  header('Cache-Control: no-store');
  llc_json(['ok'=>true]+$saved);
}
/** Polled by the initiating, logged-in browser. Never exposes OAuth codes/tokens. */
function llc_chatgpt_auth_status(): void {
  $db=llc_db(); $u=llc_cgpt_web_require($db);
  if (($_SERVER['REQUEST_METHOD']??'')!=='POST') llc_json(['error'=>'POST required'],405);
  $j=llc_read_json(); $attempt=(string)($j['attempt']??'');
  if (strlen($attempt)<32 || strlen($attempt)>200) llc_json(['error'=>'Invalid attempt'],400);
  $st=$db->prepare('SELECT status,result_label,result_error,created_at FROM chatgpt_auth_attempts WHERE state_hash=? AND user_id=? AND session_hash=? LIMIT 1');
  $st->execute([hash('sha256',$attempt),(string)$u['id'],llc_cgpt_session_hash()]);
  $r=$st->fetch();
  header('Cache-Control: no-store');
  if (!$r || time()-(int)$r['created_at']>600) { llc_cgpt_debug('auth_status',['status'=>'expired','attempt_found'=>(bool)$r]); llc_json(['status'=>'expired']); }
  llc_cgpt_debug('auth_status',['status'=>in_array($r['status'],['pending','processing','completed','failed'],true)?$r['status']:'other','age_seconds'=>time()-(int)$r['created_at']]);
  llc_json(['status'=>(string)$r['status'],'label'=>(string)($r['result_label']??''),'error'=>(string)($r['result_error']??'')]);
}
/** Only the dedicated nginx 127.0.0.1 callback listener is permitted to call this route. */
function llc_chatgpt_auth_callback(): void {
  header('Cache-Control: no-store');
  header('Referrer-Policy: no-referrer');
  header('X-Content-Type-Options: nosniff');
  header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
  $port=llc_cgpt_callback_port();
  $host=(string)($_SERVER['HTTP_HOST']??'');
  if (($_SERVER['REQUEST_METHOD']??'')!=='GET' ||
      (string)($_SERVER['SERVER_PORT']??'')!==(string)$port ||
      !hash_equals('127.0.0.1:'.$port,$host) ||
      !in_array((string)($_SERVER['REMOTE_ADDR']??''),['127.0.0.1','::1'],true)) {
    llc_cgpt_debug('loopback_rejected',['reason'=>'listener_validation']);
    http_response_code(403); exit('Forbidden');
  }
  if (!llc_cgpt_enabled()) { llc_cgpt_debug('loopback_rejected',['reason'=>'feature_disabled']); http_response_code(403); exit('ChatGPT connections disabled'); }
  // Same nginx->PHP route as the real callback: confirms the listener, routing,
  // PHP-FPM and config are ready, without creating an OAuth attempt or touching
  // secrets. Cross-origin browser checks intentionally send no credentials.
  if (isset($_GET['probe']) && $_GET['probe'] === '1') {
    llc_cgpt_debug('loopback_probe',['ready'=>true]);
    header('Access-Control-Allow-Origin: *');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['service'=>'locallightchat-chatgpt-loopback', 'ready'=>true], JSON_UNESCAPED_SLASHES);
    return;
  }
  // FastCGI QUERY_STRING contains the internal action prefix. Strip it before verification.
  $query=(string)($_SERVER['QUERY_STRING']??'');
  if (str_starts_with($query,'action=chatgpt_auth_callback&')) $query=substr($query,strlen('action=chatgpt_auth_callback&'));
  $raw='http://127.0.0.1:'.$port.'/auth/callback?'.$query;
  $success=false;
  try { $db=llc_db(); llc_cgpt_complete_callback($db,$raw,null); $success=true; }
  catch (Throwable $e) { llc_cgpt_debug('loopback_failed',llc_cgpt_debug_failure($e)); http_response_code(400); }
  header('Content-Type: text/html; charset=utf-8');
  $heading=$success?'ChatGPT connected':'ChatGPT connection not completed';
  $message=$success?'Return to LocalLightChat. This tab can now be closed.':
    'Return to LocalLightChat to see the result or try again. You can also use the manual callback fallback.';
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LocalLightChat — ChatGPT</title></head>';
  echo '<body style="font:16px system-ui,sans-serif;max-width:32rem;margin:16vh auto;padding:1rem"><h1>'.htmlspecialchars($heading,ENT_QUOTES).'</h1><p>'.htmlspecialchars($message,ENT_QUOTES).'</p></body></html>';
}
