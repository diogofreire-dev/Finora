<?php
// site/helpers/api_tokens.php — o acesso da app para telemóvel a uma conta.
//
// Como a app entra (RFC 8252 e RFC 7636, "authorization code com PKCE"):
//   1. A app inventa um segredo (verifier) e abre pages/app_authorize.php no browser, só com o hash dele (challenge).
//   2. A pessoa entra como sempre e carrega em "Autorizar". A app nunca vê a palavra-passe.
//   3. O browser volta à app com um código: serve uma vez e dura 2 minutos.
//   4. A app troca o código + verifier por um token (POST api/v1/token). Quem apanhasse só o código, por exemplo
//      outra app a fazer-se passar pela Finora, não tem o verifier e não consegue nada.
//
// O token:
//   - é aleatório (256 bits), um por telemóvel; a base de dados guarda só o SHA-256;
//   - termina após 30 dias sem uso, 90 dias no máximo, quando a pessoa o desliga nas Definições ou quando a
//     palavra-passe muda (a mesma marca das sessões, ver session.php);
//   - não é um JWT: um JWT não se cancela na hora sem guardar à parte uma lista dos cancelados.
// Testes: tests/api_test.php

require_once __DIR__ . '/session.php';

const API_REDIRECT       = 'dev.is-a.diogofreire.finora:/auth';   // para onde o browser volta (abre a app)
const API_CODE_MINUTES   = 2;
const API_TOKEN_IDLE     = 30;    // dias sem uso
const API_TOKEN_DAYS     = 90;    // dias no máximo
const API_MAX_DEVICES    = 10;    // por conta; ao ligar mais um, sai o que está parado há mais tempo
const API_RATE_PER_MIN   = 120;   // pedidos por minuto, por token
const API_KEY_DAYS       = 30;    // dias em que uma compra repetida é reconhecida (a app pode estar dias sem rede)

function b64url(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

// O nome que a app dá ao telemóvel vem de fora: uma linha, sem caracteres de controlo e curto
function api_device_name($raw): string {
    $name = is_string($raw) ? trim(preg_replace('/\s+/u', ' ', preg_replace('/\p{C}/u', ' ', $raw) ?? '')) : '';
    return $name === '' ? 'Telemóvel' : mb_substr($name, 0, 60);
}

function api_valid_challenge($raw): bool {
    return is_string($raw) && preg_match('/^[A-Za-z0-9_-]{43}$/', $raw) === 1;   // SHA-256 em base64url
}

// Código de uso único para a conta $uid. Devolve o código; a base de dados guarda só o hash.
function api_code_create(PDO $pdo, int $uid, string $challenge, string $device): string {
    $pdo->exec('DELETE FROM api_codes WHERE expires_at < NOW() - INTERVAL 1 DAY');
    $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
    $st->execute([':id' => $uid]);
    $code = b64url(random_bytes(32));
    $pdo->prepare('INSERT INTO api_codes (code_hash, user_id, challenge, device_name, auth_mark, expires_at)
                   VALUES (:c, :u, :ch, :d, :m, NOW() + INTERVAL ' . API_CODE_MINUTES . ' MINUTE)')
        ->execute([':c' => hash('sha256', $code), ':u' => $uid, ':ch' => $challenge, ':d' => $device, ':m' => session_mark((string) $st->fetchColumn())]);
    return $code;
}

/**
 * Troca o código por um token. Devolve ['token', 'expires_at', 'user_id', 'device'] ou null.
 * O código fica gasto à primeira tentativa, certa ou errada. Se aparecer outra vez, alguém o copiou:
 * o token que saiu dele também é cancelado (RFC 6749, 4.1.2).
 */
function api_code_exchange(PDO $pdo, string $code, string $verifier): ?array {
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $code) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) return null;
    $hash = hash('sha256', $code);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT c.*, c.expires_at > NOW() AS alive, u.password_hash FROM api_codes c JOIN users u ON u.id = c.user_id
                             WHERE c.code_hash = :c FOR UPDATE');
        $st->execute([':c' => $hash]);
        $row = $st->fetch();
        if (!$row) { $pdo->commit(); return null; }
        if ($row['used_at'] !== null) {
            if ($row['token_id']) $pdo->prepare('DELETE FROM api_tokens WHERE id = :id')->execute([':id' => $row['token_id']]);
            $pdo->commit();
            return null;
        }
        $pdo->prepare('UPDATE api_codes SET used_at = NOW() WHERE code_hash = :c')->execute([':c' => $hash]);
        $ok = $row['alive']
            && hash_equals($row['challenge'], b64url(hash('sha256', $verifier, true)))
            && hash_equals(session_mark($row['password_hash']), $row['auth_mark']);
        if (!$ok) { $pdo->commit(); return null; }

        $uid   = (int) $row['user_id'];
        $token = 'fnr_' . b64url(random_bytes(32));   // o prefixo ajuda a reconhecer um token que vá parar onde não deve
        $pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, device_name, auth_mark, last_used_at, expires_at)
                       VALUES (:u, :t, :d, :m, NOW(), NOW() + INTERVAL ' . API_TOKEN_DAYS . ' DAY)')
            ->execute([':u' => $uid, ':t' => hash('sha256', $token), ':d' => $row['device_name'], ':m' => $row['auth_mark']]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE api_codes SET token_id = :t WHERE code_hash = :c')->execute([':t' => $id, ':c' => $hash]);
        api_tokens_trim($pdo, $uid);
        $st = $pdo->prepare('SELECT UNIX_TIMESTAMP(expires_at) FROM api_tokens WHERE id = :id');
        $st->execute([':id' => $id]);
        $expires = gmdate('Y-m-d\TH:i:s\Z', (int) $st->fetchColumn());
        $pdo->commit();
        return ['token' => $token, 'expires_at' => $expires, 'user_id' => $uid, 'device' => $row['device_name']];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Apaga os tokens que já não servem e, acima do máximo, os que estão parados há mais tempo
function api_tokens_trim(PDO $pdo, int $uid): void {
    $pdo->prepare('DELETE FROM api_tokens WHERE user_id = :u AND (expires_at < NOW() OR last_used_at < NOW() - INTERVAL ' . API_TOKEN_IDLE . ' DAY)')
        ->execute([':u' => $uid]);
    $st = $pdo->prepare('SELECT id FROM api_tokens WHERE user_id = :u ORDER BY last_used_at DESC, id DESC');
    $st->execute([':u' => $uid]);
    foreach (array_slice($st->fetchAll(PDO::FETCH_COLUMN), API_MAX_DEVICES) as $id) api_token_revoke($pdo, $uid, (int) $id);
}

// O token do pedido → a linha com a conta, ou null. Conta o pedido para o limite por minuto ('hits').
function api_token_use(PDO $pdo, string $token): ?array {
    if (!preg_match('/^fnr_[A-Za-z0-9_-]{43}$/', $token)) return null;
    $st = $pdo->prepare('SELECT k.id, k.user_id, k.auth_mark, k.device_name, u.username, u.email, u.password_hash,
                                s.currency, s.language, p.status AS plan_status
                         FROM api_tokens k JOIN users u ON u.id = k.user_id
                         LEFT JOIN user_settings s ON s.user_id = u.id
                         LEFT JOIN subscriptions p ON p.user_id = u.id
                         WHERE k.token_hash = :t AND k.expires_at > NOW() AND k.last_used_at > NOW() - INTERVAL ' . API_TOKEN_IDLE . ' DAY');
    $st->execute([':t' => hash('sha256', $token)]);
    $row = $st->fetch();
    if (!$row) return null;
    if (!hash_equals(session_mark($row['password_hash']), $row['auth_mark'])) {   // a palavra-passe mudou
        api_token_revoke($pdo, (int) $row['user_id'], (int) $row['id']);
        return null;
    }
    unset($row['password_hash'], $row['auth_mark']);
    // Num só UPDATE, para pedidos ao mesmo tempo não se perderem na conta
    $pdo->prepare('UPDATE api_tokens SET hits = IF(window_at > NOW() - INTERVAL 1 MINUTE, hits + 1, 1),
                          window_at = IF(window_at > NOW() - INTERVAL 1 MINUTE, window_at, NOW()), last_used_at = NOW() WHERE id = :id')
        ->execute([':id' => $row['id']]);
    $st = $pdo->prepare('SELECT hits FROM api_tokens WHERE id = :id');
    $st->execute([':id' => $row['id']]);
    $row['hits'] = (int) $st->fetchColumn();
    return $row;
}

function api_token_revoke(PDO $pdo, int $uid, int $id): bool {
    $st = $pdo->prepare('DELETE FROM api_tokens WHERE id = :id AND user_id = :u');
    $st->execute([':id' => $id, ':u' => $uid]);
    return $st->rowCount() === 1;
}

// Os telemóveis ligados à conta, para as Definições (só os que ainda conseguem entrar)
function api_devices(PDO $pdo, int $uid): array {
    $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
    $st->execute([':id' => $uid]);
    $mark = session_mark((string) $st->fetchColumn());
    $st = $pdo->prepare('SELECT id, device_name, created_at, last_used_at, TIMESTAMPDIFF(MINUTE, last_used_at, NOW()) AS idle_min FROM api_tokens
                         WHERE user_id = :u AND auth_mark = :m AND expires_at > NOW() AND last_used_at > NOW() - INTERVAL ' . API_TOKEN_IDLE . ' DAY
                         ORDER BY last_used_at DESC');
    $st->execute([':u' => $uid, ':m' => $mark]);
    return $st->fetchAll();
}
