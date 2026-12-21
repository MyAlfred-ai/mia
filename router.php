<?php
// Routeur pour le serveur PHP built-in
// Sert les fichiers statiques directement, sinon passe à index.php

$uri  = $_SERVER['REQUEST_URI'];
$path = __DIR__ . '/public' . parse_url($uri, PHP_URL_PATH);

$uriPath = (string) parse_url($uri, PHP_URL_PATH);

// Aucun script dans les dossiers de fichiers : parité avec public/.htaccess
// (un `.php` déposé dans assets/ serait exécuté par le serveur de dev).
if (preg_match('#^/(assets|downloads)/.*\.(php[0-9]?|phtml|pht|phar|phps)(/|$)#i', $uriPath) === 1) {
    http_response_code(403);
    return true;
}

// Médias générés : JAMAIS servis en statique, même en dev — ils passent par
// MediaController (contrôle de session/signature), comme en production via
// public/.htaccess. Sans ça, le serveur dev livrerait le fichier en clair et
// masquerait un manquement au contrôle d'accès jusqu'au déploiement.
if (preg_match('#^/assets/(img|video)/generated/#', $uriPath) === 1) {
    require __DIR__ . '/public/index.php';
    return true;
}

// SVG en bac à sable : parité avec public/.htaccess (ouvert directement, un
// SVG exécuterait son script dans l'origine de MIA).
if (is_file($path) && preg_match('/\.svg$/i', $uriPath) === 1) {
    header('Content-Type: image/svg+xml');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    return true;
}

if (is_file($path)) {
    return false; // Laisser PHP servir le fichier statique
}

require __DIR__ . '/public/index.php';
