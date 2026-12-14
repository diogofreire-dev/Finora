-- API: proteção contra compras registadas duas vezes.
-- O schema.sql já inclui esta tabela; este ficheiro serve para aplicar só esta mudança.
USE pap;

-- Compras registadas pela app (ver site/api/write.php): a chave que a app manda com cada compra nova, para um
-- pedido repetido por falha de rede não a registar duas vezes. Apagadas ao fim de 30 dias.
CREATE TABLE IF NOT EXISTS api_requests (
  user_id        INT UNSIGNED NOT NULL,
  key_hash       CHAR(64)     NOT NULL,
  body_hash      CHAR(64)     NOT NULL,             -- a mesma chave com outros dados é um erro da app
  transaction_id INT UNSIGNED NULL,                 -- sem chave estrangeira: se a compra for apagada, fica a saber-se que existiu
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, key_hash),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
