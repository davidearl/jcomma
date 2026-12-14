<?php

/* Retrieves a jcomma recipe from the given URL; goes via the server because of cross origin policy.
   Checks it is a JSON object with a recipeVersion before serving it.

   SSRF defences:
   - https only, port 443 only, no userinfo, hostname must be a plain DNS name (no IP literals,
     no numeric/hex/octal forms that libcurl would parse as an address and so bypass the pinning)
   - we resolve the name ourselves, require EVERY address to be globally routable, then pin curl to
     the validated address with CURLOPT_RESOLVE, so there is no check/use gap for DNS rebinding;
     TLS still verifies the certificate against the real hostname
   - redirects are followed by hand, and every hop goes through the same checks
   - proxies from the environment are disabled (they would bypass the pinning)
   - timeouts and a response size cap

   Needs PHP >= 5.5 (CURLOPT_RESOLVE) and libcurl >= 7.21.3. */

define('MAX_REDIRECTS', 5);
define('MAX_BYTES', 1048576);   /* 1MB is plenty for a recipe */
define('CONNECT_TIMEOUT', 5);
define('TOTAL_TIMEOUT', 15);

function fail($code, $msg) {
  header($code == 400 ? "HTTP/1.1 400 Bad Request" : "HTTP/1.1 404 Not Found");
  header('Content-Type: text/plain; charset=utf-8');
  die($msg);
}

/* does binary address $bin (4 or 16 bytes) fall inside "net/bits"? */
function cidr_match($bin, $cidr) {
  list($net, $bits) = explode('/', $cidr);
  $netbin = inet_pton($net);
  if (strlen($netbin) != strlen($bin)) { return FALSE; }
  $bits = (int)$bits;
  $bytes = $bits >> 3;
  $rem = $bits & 7;
  if ($bytes && substr($bin, 0, $bytes) !== substr($netbin, 0, $bytes)) { return FALSE; }
  if ($rem) {
    $mask = (0xFF << (8 - $rem)) & 0xFF;
    if ((ord($bin[$bytes]) & $mask) !== (ord($netbin[$bytes]) & $mask)) { return FALSE; }
  }
  return TRUE;
}

/* Our own list rather than FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE, which has historically had gaps
   on IPv6 (and misses CGNAT 100.64/10 entirely). */
function is_public_ip($ip) {
  $bin = @inet_pton($ip);
  if ($bin === FALSE) { return FALSE; }

  if (strlen($bin) == 4) {
    $blocked = array(
      '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
      '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
      '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    );
    foreach ($blocked as $cidr) { if (cidr_match($bin, $cidr)) { return FALSE; } }
    return TRUE;
  }

  /* IPv6: allow-list global unicast 2000::/3 only. That excludes ::1, fc00::/7, fe80::/10, ff00::/8,
     ::ffff:0:0/96 (v4-mapped), 64:ff9b::/96 (NAT64) etc. wholesale. Then carve out the bits of
     2000::/3 that embed IPv4 or are not public. */
  if (! cidr_match($bin, '2000::/3')) { return FALSE; }
  $blocked = array(
    '2001::/23',      /* IETF protocol assignments, includes Teredo 2001::/32 */
    '2001:db8::/32',  /* documentation */
    '2002::/16',      /* 6to4, embeds an IPv4 address */
    '3fff::/20',      /* documentation */
    '5f00::/16',      /* SRv6 SIDs */
  );
  foreach ($blocked as $cidr) { if (cidr_match($bin, $cidr)) { return FALSE; } }
  return TRUE;
}

/* Returns array('host'=>, 'path'=>, 'url'=>) for an acceptable https URL, else FALSE. The URL we hand to
   curl is rebuilt from the parsed parts, so parse_url and libcurl can't disagree about the host. */
function parse_https_url($url) {
  if (preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $url)) { return FALSE; }   /* controls, space, non-ASCII, backslash */
  $u = parse_url($url);
  if (! $u || ! isset($u['scheme']) || ! isset($u['host'])) { return FALSE; }
  if (strtolower($u['scheme']) !== 'https') { return FALSE; }
  if (isset($u['user']) || isset($u['pass'])) { return FALSE; }
  if (isset($u['port']) && $u['port'] != 443) { return FALSE; }

  $host = strtolower(rtrim($u['host'], '.'));
  /* at least two labels, and the last must start with a letter: this rejects 127.1, 2130706433, 0x7f.1
     etc., which libcurl would treat as IP addresses and connect to directly, ignoring CURLOPT_RESOLVE */
  if (strlen($host) > 253 ||
      ! preg_match('~^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$~', $host)) {
    return FALSE;
  }
  $path = isset($u['path']) && $u['path'] !== '' ? $u['path'] : '/';
  $query = isset($u['query']) ? '?' . $u['query'] : '';
  return array('host' => $host, 'path' => $path, 'url' => 'https://' . $host . $path . $query);
}

/* Returns the list of addresses for $host, or an empty array if it doesn't resolve or if ANY address is
   non-public (we refuse mixed answers rather than picking the good ones). */
function resolve_public($host) {
  /* trailing dot: make it a fully qualified lookup so resolver search domains can't be appended */
  $recs = @dns_get_record($host . '.', DNS_A + DNS_AAAA);
  if (! $recs) { return array(); }
  $ips = array();
  foreach ($recs as $rec) {
    if ($rec['type'] === 'A') { $ips[] = $rec['ip']; }
    else if ($rec['type'] === 'AAAA') { $ips[] = $rec['ipv6']; }
  }
  if (! $ips) { return array(); }
  foreach ($ips as $ip) {
    if (! is_public_ip($ip)) { return array(); }
  }
  return array_values(array_unique($ips));
}

/* one request, pinned to $ip. Does not follow redirects. */
function fetch_pinned($url, $host, $ip) {
  $location = NULL;
  $body = '';
  $tooBig = FALSE;
  $pin = $host . ':443:' . (strpos($ip, ':') !== FALSE ? "[{$ip}]" : $ip);

  $ch = curl_init();
  curl_setopt_array($ch, array(
    CURLOPT_URL => $url,
    CURLOPT_RESOLVE => array($pin),
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_FOLLOWLOCATION => FALSE,
    CURLOPT_PROXY => '',                 /* an env-configured proxy would do its own DNS */
    CURLOPT_SSL_VERIFYPEER => TRUE,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_CONNECTTIMEOUT => CONNECT_TIMEOUT,
    CURLOPT_TIMEOUT => TOTAL_TIMEOUT,
    CURLOPT_USERAGENT => 'jcomma 3.0 (https://jcomma.davidearl.uk)',
    CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$location) {
      if (stripos($line, 'location:') === 0) { $location = trim(substr($line, 9)); }
      return strlen($line);
    },
    CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$body, &$tooBig) {
      if (strlen($body) + strlen($data) > MAX_BYTES) { $tooBig = TRUE; return 0; }   /* aborts the transfer */
      $body .= $data;
      return strlen($data);
    },
  ));
  curl_exec($ch);
  $errno = curl_errno($ch);
  $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return array('errno' => $errno, 'status' => $status, 'location' => $location, 'body' => $body, 'toobig' => $tooBig);
}

/* resolve a Location header against the URL it came from; the result is revalidated by parse_https_url */
function absolute_url($p, $loc) {
  if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $loc)) { return $loc; }
  if (substr($loc, 0, 2) === '//') { return 'https:' . $loc; }
  if ($loc !== '' && $loc[0] === '/') { return 'https://' . $p['host'] . $loc; }
  if ($loc !== '' && $loc[0] === '?') { return 'https://' . $p['host'] . $p['path'] . $loc; }
  return 'https://' . $p['host'] . preg_replace('~[^/]*$~', '', $p['path']) . $loc;
}

/* ---- main ---- */

if (empty($_GET['recipe']) || ! is_string($_GET['recipe'])) { fail(400, '?recipe=... required'); }
$recipe = $_GET['recipe'];
if (! preg_match('~^https://~i', $recipe)) {
  fail(400, "recipe=... doesn't look like an https URL");
}

/* get the real file rather than a download page from various file storage systems */
if (preg_match('~^(https://drive\\.google\\.com)/file/d/([^/]+)/.*$~', $recipe, $m)) {
  $recipe = "{$m[1]}/uc?export=download&id={$m[2]}";
} else if (preg_match('~^(https://www\\.dropbox\\.com/s/[^/]+/[^\\?]+\\?dl).*$~', $recipe, $m)) {
  $recipe = "{$m[1]}=1";
}

$url = $recipe;
$body = NULL;
for ($hop = 0; $hop <= MAX_REDIRECTS; $hop++) {
  $p = parse_https_url($url);
  if (! $p) { fail($hop ? 404 : 400, $hop ? 'cannot fetch recipe from URL' : "recipe=... isn't an acceptable https URL"); }

  $ips = resolve_public($p['host']);
  if (! $ips) { fail(404, 'cannot fetch recipe from URL'); }    /* deliberately vague: don't act as a scanner oracle */

  foreach ($ips as $ip) {
    $res = fetch_pinned($p['url'], $p['host'], $ip);
    if ($res['errno'] != 7) { break; }    /* 7 = CURLE_COULDNT_CONNECT: try the next validated address */
  }
  if ($res['errno'] || $res['toobig']) { fail(404, 'cannot fetch recipe from URL'); }

  if (in_array($res['status'], array(301, 302, 303, 307, 308))) {
    if ($res['location'] === NULL || $res['location'] === '') { fail(404, 'cannot fetch recipe from URL'); }
    $url = absolute_url($p, $res['location']);
    continue;
  }
  if ($res['status'] != 200) { fail(404, "cannot fetch recipe from URL, status: {$res['status']}"); }
  $body = $res['body'];
  break;
}
if ($body === NULL) { fail(404, 'cannot fetch recipe from URL: too many redirects'); }

$j = json_decode($body);
if (! is_object($j)) { fail(404, 'cannot decode recipe JSON'); }
if (empty($j->recipeVersion)) { fail(404, 'no recipeVersion: not a jcomma recipe'); }
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
echo $body;
