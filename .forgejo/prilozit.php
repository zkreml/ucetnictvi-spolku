<?php
// Přiloží soubor k vydání na Forgejo; vydání založí, když ještě není. Volá ho .forgejo/workflows/vydani.yml.
$file = $argv[1]; $tag = getenv('TAG'); $name = basename($file);
$api = getenv('GITHUB_SERVER_URL') . '/api/v1/repos/' . getenv('GITHUB_REPOSITORY') . '/releases';
function call(string $method, string $url, $body = null, array $ok = [200, 201, 204]): ?array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => array_merge(['Authorization: token ' . getenv('TOKEN'), 'Accept: application/json'], is_string($body) ? ['Content-Type: application/json'] : [])]);
    if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
    $r = curl_exec($c); $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($code === 404 && $method === 'GET') return null;
    if (!in_array($code, $ok, true)) { fwrite(STDERR, "$method $url: HTTP $code " . curl_error($c) . ' ' . substr((string)$r, 0, 300) . "\n"); exit(1); }
    return json_decode((string)$r, true) ?: [];
}
$rel = call('GET', "$api/tags/" . rawurlencode($tag))
    ?? call('POST', $api, json_encode(['tag_name' => $tag, 'name' => $tag, 'body' => "Pro instalaci stáhni přiložený $name. Archivy se zdrojovým kódem neobsahují potřebné knihovny."]));
foreach ($rel['assets'] ?? [] as $a) if ($a['name'] === $name) call('DELETE', "$api/{$rel['id']}/assets/{$a['id']}");
call('POST', "$api/{$rel['id']}/assets?name=" . rawurlencode($name), ['attachment' => new CURLFile($file, 'application/zip', $name)]);
echo "Přiloženo: $name k $tag\n";
