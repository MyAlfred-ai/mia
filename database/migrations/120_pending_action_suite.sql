-- Résultat d'un appel MCP approuvé, gardé sur sa carte jusqu'à la reprise de
-- la réponse (McpSuite) : la reprise ne part qu'une fois toutes les cartes MCP
-- de la même réponse tranchées, avec tous leurs résultats. NULL = rien à
-- reprendre (le cas de toutes les autres cartes).
ALTER TABLE drive_pending_actions ADD COLUMN suite_json MEDIUMTEXT NULL;
