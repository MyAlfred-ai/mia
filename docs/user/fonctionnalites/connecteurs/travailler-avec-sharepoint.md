---
title: Travailler avec SharePoint
description: Faire retrouver, lire et résumer un document ou une liste SharePoint, et faire créer, modifier, ranger ou supprimer des fichiers et des éléments de liste après approbation.
sidebar:
  order: 5
---

Une fois SharePoint relié et l'interrupteur **Fichiers SharePoint** allumé, MIA cherche et lit les
fichiers et les listes des sites que vous voyez déjà, et, à votre demande, crée, modifie, range ou
supprime — toujours après votre accord. Elle agit avec **vos** droits SharePoint, jamais au-delà : un
site auquel vous n'avez pas accès reste invisible, un dossier en lecture seule refuse l'écriture.

## Avant de commencer

- SharePoint relié : [Relier un service](relier-un-service.md). Il faut un **compte professionnel**
  Microsoft 365. Si Microsoft affiche « Approbation de l'administrateur requise », votre organisation
  réserve ce consentement à un administrateur : transmettez-lui la demande.
- L'interrupteur **Fichiers SharePoint** allumé dans le volet **Connecteurs** du menu **+** de la
  conversation.
- Un modèle qui sait piloter les connecteurs — le bandeau affiche **✓ Connecteurs**. Sinon, MIA vous
  propose la liste des modèles compatibles au moment où vous allumez l'interrupteur.

## Retrouver et lire

Demandez en langage normal. MIA choisit elle-même entre chercher, parcourir et lire.

| Vous demandez… | Ce que MIA fait |
|---|---|
| *« Retrouve la dernière procédure qualité sur SharePoint »* | Cherche dans les fichiers de vos sites, avec un extrait de chacun |
| *« Quels sont mes sites SharePoint ? »* | Liste les sites que vous suivez, ou cherche un site par son nom |
| *« Que contient la bibliothèque Documents du site Achats ? »* | Parcourt la bibliothèque : dossiers d'abord, puis fichiers |
| *« Résume ce fichier »* + l'adresse du fichier | Lit le document (Word, PDF, Excel, PowerPoint, texte…) |
| *« Quels incidents sont encore ouverts dans la liste Incidents ? »* | Lit la liste : ses colonnes et ses éléments |

Un fichier, un dossier ou une liste se désigne par son **nom**, ou par son **adresse** collée dans le
message : celle d'un fichier, d'un dossier, d'une vue de bibliothèque, d'une liste, d'un élément, d'une
page Office en ligne. Un **lien de partage** se lit aussi quand vous avez accordé les modifications.
Plusieurs fichiers portent le même nom ? MIA vous demande lequel. Un long document se lit **en entier,
partie par partie**.

## Créer, modifier, ranger

1. Demandez : *« Dépose ce compte rendu en Word dans le dossier Réunions »*, *« Ajoute cette ligne à la
   fin de notes.md »*, *« Renomme ce fichier en Procédure v2 »*, *« Range-le dans Archives »*,
   *« Copie ce dossier dans la bibliothèque Projets »*, *« Ajoute un incident à la liste Incidents :
   fuite atelier 2, urgent »*.
2. MIA prépare l'action et affiche une **carte d'approbation** : ce qui va changer, où, et un aperçu
   (le texte, les colonnes d'un élément de liste, le nombre de passages remplacés).
3. Cliquez **Approuver**. La carte affiche le lien vers le résultat.

**Annuler** ne change rien. Sans réponse de votre part, la carte expire au bout de 30 minutes.

- **Rien n'est écrasé à la création** : si un fichier porte déjà ce nom, MIA vous le dit et ne crée
  rien.
- **Un fichier texte** (Markdown, CSV, txt…) se modifie par morceaux : ajouter à la fin, remplacer un
  passage exact. **Un document Word, PDF, Excel ou PowerPoint** se refait en entier à partir du texte :
  sa mise en forme actuelle est perdue, la carte le dit. Si la bibliothèque garde l'historique des
  versions, la précédente y reste.
- **Si quelqu'un a modifié l'élément** entre la carte et votre clic, rien n'est fait : redemandez, MIA
  repartira de la version à jour.
- **Une liste** : MIA remplit les colonnes texte, nombre, devise, date, oui/non et choix. Une valeur
  hors des choix permis est refusée avec la liste des choix ; une date sans heure garde le même jour
  partout.

## Supprimer

*« Supprime le brouillon v1 »*, *« Retire l'élément 12 de la liste Incidents »* : toujours par une
carte, qui dit pour un dossier combien d'éléments partent avec lui.

- Un **fichier** ou un **dossier** supprimé va dans la **corbeille du site**, d'où vous le restaurez.
- Un **élément de liste** : considérez la suppression comme définitive — Microsoft ne garantit pas
  son passage par la corbeille.
- Une suppression n'est **jamais** faite sans votre clic, même par une
  [tâche programmée](../conversations/programmer-une-tache.md) réglée pour agir sans validation.

## Résultat

L'action faite apparaît dans la conversation avec un lien pour l'ouvrir dans SharePoint. MIA garde le
fil : au message suivant, *« ajoute-lui une conclusion »* vise bien le fichier qu'elle vient d'écrire.

## Limites

- **Pas de changement de bibliothèque en un geste.** Pour passer un fichier d'une bibliothèque à une
  autre, MIA propose une copie, puis la suppression de l'original une fois la copie vérifiée.
- **Ni bibliothèque entière, ni site, ni liste** : MIA ne les crée ni ne les supprime, et ne touche pas
  aux autorisations de partage.
- **Colonnes liées, calculées ou de personnes** : elles se lisent, mais se remplissent dans SharePoint.
- **Fichiers trop lourds** : au-delà de la taille lue pour une pièce jointe, MIA le dit et ne lit rien.

## Voir aussi

- [Relier un service](relier-un-service.md) — connecter SharePoint, vérifier les autorisations
- [Utiliser un connecteur](utiliser-un-connecteur.md) — allumer, approuver, comprendre la trace
- [Retrouver un fichier dans Google Drive](retrouver-un-fichier-drive.md) — le même usage, côté Google
