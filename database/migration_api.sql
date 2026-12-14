-- API para a app de telemóvel: tokens e códigos de autorização.
-- O schema.sql já inclui estas tabelas; este ficheiro serve para aplicar só esta mudança.
USE pap;

-- Acesso da app para telemóvel (ver site/helpers/api_tokens.php). Guardam-se só hashes: nem o código
-- nem o token se conseguem ler a partir da base de dados ou de um backup.
CREATE TABLE IF NOT EXISTS api_tokens (
  id           INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  user_id      INT UNSIGNED NOT NULL,
  token_hash   CHAR(64)     NOT NULL UNIQUE,
  device_name  VARCHAR(60)  NOT NULL,
  auth_mark    CHAR(64)     NOT NULL,               -- marca da palavra-passe: se ela mudar, o token deixa de valer
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME     NOT NULL,
  expires_at   DATETIME     NOT NULL,
  window_at    DATETIME     NULL,                   -- limite de pedidos: início do minuto atual…
  hits         INT UNSIGNED NOT NULL DEFAULT 0,     -- …e quantos já houve
  INDEX idx_api_tokens_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Códigos de uso único que a app troca por um token (duram 2 minutos)
CREATE TABLE IF NOT EXISTS api_codes (
  code_hash    CHAR(64)     PRIMARY KEY,
  user_id      INT UNSIGNED NOT NULL,
  challenge    CHAR(43)     NOT NULL,               -- PKCE: SHA-256 do segredo que só a app tem
  device_name  VARCHAR(60)  NOT NULL,
  auth_mark    CHAR(64)     NOT NULL,
  expires_at   DATETIME     NOT NULL,
  used_at      DATETIME     NULL,
  token_id     INT UNSIGNED NULL,                   -- o token que saiu dele, para o cancelar se o código reaparecer
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
