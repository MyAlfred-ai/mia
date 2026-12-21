-- Connecteurs MCP personnalisés : un administrateur déclare un serveur MCP
-- distant (Streamable HTTP) que les utilisateurs allument dans le menu « + ».
--
--  - auth_mode   : none (aucune authentification), key (clé de l'organisation,
--                  partagée : tout le monde agit sous cette clé chez la cible),
--                  oauth (chacun se connecte avec son compte, jetons dans
--                  user_drive_tokens, fournisseur « mcp:<id> ») ;
--  - auth_header : en-tête qui porte la clé (« Authorization » = Bearer) ;
--  - secret_enc  : clé chiffrée (Encryption), jamais affichée ;
--  - audience    : all (tout le monde) ou groups (mcp_connector_groups) ;
--  - tools_json, instructions, server_json : dernière liste des outils, mode
--                  d'emploi et identité rendus par le serveur (relus au test et
--                  toutes les heures, jamais pendant un message) ;
--  - modes_json  : réglage de chaque outil (read, approve, off) ;
--  - review_json : outils apparus ou changés depuis la relecture de
--                  l'administrateur (point à régler) ;
--  - probe_*     : dernier essai de connexion ;
--  - oauth_json  : métadonnées OAuth et client enregistré (lot 2).
CREATE TABLE mcp_connectors (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name              VARCHAR(60)  NOT NULL,
    url               VARCHAR(500) NOT NULL,
    auth_mode         ENUM('none','key','oauth') NOT NULL DEFAULT 'key',
    auth_header       VARCHAR(60)  NOT NULL DEFAULT 'Authorization',
    secret_enc        TEXT         NULL,
    description       TEXT         NULL,
    color             CHAR(7)      NOT NULL DEFAULT '#6366f1',
    audience          ENUM('all','groups') NOT NULL DEFAULT 'all',
    is_active         TINYINT(1)   NOT NULL DEFAULT 0,
    send_instructions TINYINT(1)   NOT NULL DEFAULT 1,
    tools_json        MEDIUMTEXT   NULL,
    modes_json        TEXT         NULL,
    review_json       TEXT         NULL,
    instructions      TEXT         NULL,
    server_json       TEXT         NULL,
    tools_at          DATETIME     NULL,
    probe_ok          TINYINT(1)   NULL,
    probe_error       VARCHAR(255) NOT NULL DEFAULT '',
    probe_at          DATETIME     NULL,
    oauth_json        TEXT         NULL,
    created_by        INT UNSIGNED NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_mcp_connectors_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE mcp_connector_groups (
    connector_id INT UNSIGNED NOT NULL,
    group_id     INT UNSIGNED NOT NULL,
    PRIMARY KEY (connector_id, group_id),
    KEY idx_mcp_groups_group (group_id),
    CONSTRAINT fk_mcp_groups_connector FOREIGN KEY (connector_id) REFERENCES mcp_connectors (id) ON DELETE CASCADE,
    CONSTRAINT fk_mcp_groups_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
