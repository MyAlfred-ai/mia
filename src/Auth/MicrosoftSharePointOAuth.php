<?php

declare(strict_types=1);

/**
 * OAuth de SHAREPOINT par utilisateur (connecteur du chat). Mécanique
 * commune : MicrosoftUserOAuth (application Azure du login, URI de
 * redirection du login, jetons roulants). Le state `mssharepoint_` fait
 * router le retour par AuthController::callback() vers
 * UserSettingsController::sharepointCallback().
 *
 * À NE PAS CONFONDRE avec les deux autres accès SharePoint du dépôt :
 *   - `SharePointProvider` : client credentials APPLICATIF, synchronisation
 *     d'un dossier vers une base de connaissances (jamais le chat) ;
 *   - `MicrosoftOAuth` : OneDrive personnel, source de bases.
 * Celui-ci est DÉLÉGUÉ : l'assistant ne voit que les sites, bibliothèques,
 * dossiers et listes que la personne voit déjà dans SharePoint.
 *
 * ── SCOPES, ET POURQUOI CEUX-LÀ (permissions-reference, relue le 2026-12-17) ─
 *   - `Sites.Read.All` (« Read items in all site collections », consentement
 *     administrateur : NON) : sites, bibliothèques, listes, recherche
 *     (POST /search/query), lecture des documents et des éléments de liste.
 *   - `Sites.ReadWrite.All` (« Edit or delete items in all site collections »,
 *     consentement administrateur : NON) : créer, modifier, déplacer, copier
 *     et supprimer des documents et des éléments de liste. Les pages Graph de
 *     ces gestes le citent parmi les permissions acceptées (driveitem-delete,
 *     put-content, copy, listitem-create/update/delete, shares-get).
 *
 * JAMAIS demandés :
 *   - `Files.ReadWrite.All` : ouvrirait aussi TOUT le OneDrive personnel de la
 *     personne et les fichiers partagés avec elle, au-delà de SharePoint ;
 *   - `Sites.Manage.All` / `Sites.FullControl.All` : création ou suppression
 *     de bibliothèques et de listes entières, droits du site.
 *
 * `Sites.ReadWrite.All` permet côté API de supprimer ce que la personne peut
 * supprimer : le garde-fou est APPLICATIF — chaque écriture (création,
 * modification, déplacement, copie, suppression) passe par une carte
 * d'approbation, une suppression n'est JAMAIS exécutée sans carte (même dans
 * une tâche « sans validation »), et elle envoie l'élément dans la corbeille
 * du site (jamais `permanentDelete`).
 *
 * `Sites.Read.All` est demandé EN PLUS bien qu'il soit un sous-ensemble : si
 * l'annuaire n'accorde que la lecture, le jeton revient avec lui seul et le
 * connecteur fonctionne en consultation au lieu d'échouer entièrement.
 *
 * Les comptes Microsoft PERSONNELS n'ont pas SharePoint (« Not supported »
 * sur les pages Graph des sites et de la recherche).
 *
 * Les scopes réellement accordés sont stockés (colonne `scope`) et vérifiés
 * par UserSharePointService (canRead / canWrite).
 */
class MicrosoftSharePointOAuth extends MicrosoftUserOAuth
{
    public const SCOPES = [
        'offline_access',        // produit le refresh token
        'User.Read',             // adresse du compte connecté (affichage)
        'Sites.Read.All',        // sites, bibliothèques, listes, recherche, lecture
        'Sites.ReadWrite.All',   // écritures et suppressions approuvées UNIQUEMENT
    ];

    public const STATE_PREFIX   = 'mssharepoint_';
    protected const SESSION_KEY = 'mssharepoint_oauth_state';
    protected const LOG_LABEL   = 'SharePoint OAuth';
}
