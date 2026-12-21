---
title: Retrouver un fichier dans Google Drive
description: Décrire le fichier comme vous le feriez à un collègue — qui l'a partagé, quand, quel format — et laisser MIA le retrouver dans votre Drive, ou lister vos fichiers récents.
sidebar:
  order: 2
---

Vous n'avez pas besoin du nom exact d'un fichier pour que MIA le retrouve. Décrivez-le : son sujet,
la personne qui vous l'a envoyé, la période, le format. MIA traduit cette description en recherche
dans votre Google Drive, puis vous montre les fichiers trouvés avant de les ouvrir.

## Avant de commencer

- Votre Google Drive est relié (**Réglages → Comptes connectés**) et le connecteur **Fichiers Google
  Drive** est allumé dans le menu **+** — ou **Laisser MIA choisir** l'est. Voir
  [Utiliser un connecteur](utiliser-un-connecteur.md).
- Le modèle de la conversation sait se servir des connecteurs : le bandeau affiche **✓ Connecteurs**.

## Étapes

1. Décrivez le fichier dans votre message, avec ce que vous en savez :
   - *« Retrouve le devis que Paul m'a envoyé en mars »* ;
   - *« La présentation du salon de Lyon, modifiée ce mois-ci »* ;
   - *« Les PDF partagés avec moi la semaine dernière »* ;
   - *« Le tableur du budget, dans mon dossier Finance »*.
2. MIA cherche, puis vous répond avec les fichiers trouvés : nom, date, propriétaire et lien. S'il
   reste plusieurs candidats sérieux, elle vous demande lequel ouvrir plutôt que de choisir à votre
   place.
3. Demandez-lui de lire, résumer ou comparer le fichier retenu.

## Les fichiers récents

Sans aucun mot-clé : *« le document sur lequel je travaillais hier »*, *« les derniers fichiers que
j'ai modifiés »*. MIA liste vos fichiers les plus récemment ouverts ou modifiés.

## Résultat

La pile d'actions au-dessus de la réponse indique **Recherche dans Google Drive** (ou **Fichiers
récents de Google Drive**), avec ce qui a été cherché. Les liens de la réponse ouvrent le fichier dans
Google Drive.

## Cas particuliers

- **Donner le dossier aide toujours** : *« dans mon dossier 01-CLIENTS »* borne la recherche à ce dossier
  et à ses sous-dossiers ; le reste de votre Drive ne fait plus de bruit.
- **La personne qui a partagé** se désigne de préférence par son adresse email. Avec seulement son nom,
  MIA cherche ce nom dans les fichiers.
- **Un extrait du contenu** accompagne chaque fichier quand votre administrateur a choisi le moteur de
  recherche de Google : MIA choisit alors le bon document sans les ouvrir tous. Sinon, elle s'appuie
  sur le nom, la date et le propriétaire.
- **Majuscules et accents** n'ont pas d'importance.

## En cas de problème

| Ce qui arrive | Quoi faire |
|---|---|
| MIA ne trouve pas un fichier que vous voyez dans Drive | Donnez un mot distinctif de son nom, ou le dossier où il se trouve. Vérifiez aussi qu'il est dans Mon Drive, partagé avec vous ou dans un Drive partagé dont vous êtes membre. |
| MIA trouve trop de fichiers | Ajoutez une précision : période, format, personne, dossier. |
| MIA dit qu'elle n'a pas accès à vos fichiers | Reliez de nouveau votre Google Drive en laissant toutes les cases cochées. |
