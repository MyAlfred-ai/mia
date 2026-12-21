---
title: Sauvegarder la configuration
description: Exporter la configuration de l'instance, savoir ce qu'elle contient et ne contient pas, et la restaurer.
sidebar:
  order: 5
---

**Administration → Maintenance → Données → Sauvegarde.** L'export de la configuration est une copie de ce que vous avez
réglé : à faire avant une série de changements, ou pour garder une trace. Ce n'est **pas** une
sauvegarde complète de l'instance.

## Ce que contient l'export

| Contient | Ne contient pas |
|---|---|
| Utilisateurs et groupes, assistants, bases de connaissances et leurs documents, outils, clés, réglages, avatars, logos, modèles PowerPoint et Word de l'entreprise | Les **conversations**, leurs messages et leurs tables de travail, la **mémoire** de chaque personne, les **workflows** et les **tâches programmées**, les liens de partage, l'historique de consommation, les photos de profil |

L'archive contient les mots de passe hachés et les clés chiffrées de l'instance : **conservez-la en
lieu sûr**, comme une clé.

Les sauvegardes complètes — conversations comprises — sont assurées par MyAlfred.

## Exporter

Cliquez **Télécharger la sauvegarde**. Vous obtenez une archive nommée d'après l'application et la
date et l'heure : `MIA-sauvegarde-AAAA-MM-JJ-HHMMSS.zip`.

## Restaurer

**La restauration remplace** les utilisateurs, groupes, assistants, bases, outils, clés et réglages
par ceux de l'archive. **C'est tout ou rien**, base et fichiers : si quelque chose échoue, rien ne
change.

1. Choisissez l'archive `.zip`, quelle que soit sa taille.
2. Tapez **REMPLACER** pour confirmer, puis **Restaurer**.
3. Gardez la page ouverte : la barre montre l'envoi, puis la restauration.

Les bases de connaissances sont ensuite réindexées en arrière-plan. Une archive issue d'une version
plus récente de MIA est refusée.

## Revenir en arrière

Juste avant chaque restauration, MIA garde sur le serveur une copie de la configuration en place.
Après la restauration, la carte **Revenir à l'état d'avant la restauration** l'annule : tapez
**REMPLACER**, puis **Revenir à l'état d'avant**.

La carte **Sauvegardes gardées sur le serveur** liste ces copies et les archives envoyées — les trois
plus récentes de chaque sorte. Chacune se télécharge ou se restaure.

## Les comptes

Les conversations, la mémoire, les tâches et les workflows restent en place pendant une restauration.
Pour qu'ils ne passent jamais d'une personne à une autre, la restauration est **refusée** si un compte
de l'archive est une autre personne que le compte du même numéro ici. Un compte absent de l'archive est
retiré : ses conversations restent, et reviennent avec lui si vous revenez en arrière.

Avant de restaurer, contactez MyAlfred : une restauration mal choisie peut séparer des conversations
de leurs utilisateurs.

## En cas de problème

| Ce qui arrive | Quoi faire |
|---|---|
| L'archive est refusée | Elle vient d'une version plus récente de MIA. Voir avec MyAlfred. |
| « Cette sauvegarde ne correspond pas aux comptes de cette instance » | Un compte de l'archive est une autre personne que le compte du même numéro ici. Restaurez sur une instance neuve, ou voyez avec MyAlfred. |
| « Place insuffisante sur le disque » | Libérez de la place sur le serveur, ou voyez avec MyAlfred. Rien n'a été modifié. |
| Des fichiers sont « écartés » dans le récapitulatif | Ils n'avaient rien à faire dans l'archive (un fichier qui n'est pas une image dans les avatars ou les logos, par exemple). Le reste est restauré. |
| Des bases affichent « Vectorisation en cours » après une restauration | Normal : la réindexation tourne en arrière-plan. |
