-- Délai avant le premier mot d'une réponse (ms), compté depuis le début du
-- tour côté serveur : préparation, extraits des documents et des bases,
-- recherches et réflexion du modèle compris — ce que la personne attend
-- vraiment. `response_ms` (temps de génération seul) ne le disait pas.
-- NULL = non mesuré (réponse en erreur, message d'avant cette migration).
-- Lu par la vue d'ensemble de la page Consommation (UsageInsights).

ALTER TABLE messages
    ADD COLUMN first_token_ms INT UNSIGNED NULL DEFAULT NULL AFTER response_ms;
