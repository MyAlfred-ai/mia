---
title: Rechercher sur Internet
description: Laisser MIA vérifier une information en ligne avant de répondre, ou l'en empêcher.
sidebar:
  order: 6
---

La **Recherche Internet** est un connecteur sans compte à relier : MIA cherche sur le web public avant
de répondre, quand votre question le demande — actualité, chiffre récent, texte officiel. Elle sait
aussi **lire une page précise** dont vous collez l'adresse.

## Avant de commencer

Le modèle de la conversation sait chercher : le bandeau affiche **✓ Internet**. Sinon, choisissez un
autre modèle — voir [Choisir un modèle](../modeles/choisir-un-modele.md).

## Étapes

1. Ouvrez le menu **+**, section **Sources** : la ligne **Recherche Internet** est allumée par
   défaut.
2. Posez votre question. MIA décide elle-même de chercher, quand sa réponse le demande.

## Résultat

La ligne **Recherche sur Internet** apparaît dans la pile d'actions au-dessus de la réponse. Sous la
réponse, une pastille **« N sources »** (les icônes des sites s'y superposent) liste les pages
consultées.

## Les sources

- Un clic sur la pastille la déplie en une liste numérotée : icône, titre, site et extrait de chaque
  page.
- Les renvois **[1]**, **[2]**… du texte restent des liens : un clic ouvre la page dans un nouvel
  onglet, et le survol (au téléphone, un premier toucher) montre une bulle avec la source.
- Les icônes et les extraits sont lus par MIA quelques secondes après la réponse ; votre navigateur ne
  contacte jamais les sites cités. Le site affiché est toujours l'adresse réelle de la page.
- Copier ou exporter une réponse transforme la pastille en liste lisible — sauf avec Gemini et
  Mistral (ci-dessous) : leurs sources ne partent ni dans une copie ni dans un export.
- Avec **Gemini** (recherche Google) et **Mistral**, les sources ne s'affichent que **pendant que la
  réponse s'écrit** : leurs conditions d'utilisation interdisent de les conserver, donc il n'y a plus
  de pastille après un rechargement de la page, et une copie ou un export de la réponse ne les reprend
  pas. Avec Gemini, les suggestions de recherche de Google accompagnent la réponse.
- Une réponse coupée par sa longueur maximale garde sa pastille : la note qui dit pourquoi elle
  s'arrête reste sous le texte. Arrêtée avec **Stop**, elle n'a pas de sources.
- Si votre organisation a coupé la lecture des pages citées, la pastille ne montre que les titres
  donnés par le modèle et des initiales, et il n'y a plus de fiche illustrée.

## La fiche illustrée

Quand votre question porte sur **une chose précise et identifiable** — un lieu, un monument, une
entreprise, un produit, une œuvre, une personnalité publique, une espèce — la réponse peut s'ouvrir sur
une **fiche** : titre, sous-titre, trois à six repères clés, la source, une image principale et jusqu'à
trois petites images. Elle n'apparaît jamais pour un remue-méninges, une méthode, un conseil, un calcul
ou une comparaison, et il n'y en a qu'une par réponse. Demander à **voir des images** (« montre-moi trois
tableaux de Klimt », « à quoi ressemble… ») fait aussi répondre par une fiche, même pour plusieurs
œuvres ou objets : ses images s'affichent d'elles-mêmes.

- Sur ordinateur, la fiche flotte **à droite du texte** ; quand la réponse est courte (une demande
  d'images, quelques lignes), elle s'affiche en pleine largeur au-dessus du texte, photos à gauche et
  repères à droite. Sur téléphone, elle prend toute la largeur **en haut de la réponse**.
- Les images viennent de la **photothèque libre Wikimedia Commons** (celle de Wikipédia), puis des
  **pages que la recherche a réellement trouvées**. MIA les cherche, les télécharge, les vérifie et les
  réduit elle-même : votre navigateur ne contacte ni Wikimedia ni les sites. Seuls les mots de la
  recherche (par exemple « Eiffel Tower ») partent chez Wikimedia.
- La légende d'une photo de Commons ouvre la page du fichier, qui nomme son auteur et sa licence ; le
  survol de la légende les affiche aussi. La légende d'une autre image nomme le site et ouvre la page.
- Commons n'a pas de photo d'une petite entreprise, d'une marque peu connue ni d'une actualité très
  récente : la fiche montre alors les images des pages trouvées, ou aucune. Les sites de photos
  (Unsplash, Pexels, Getty, Pinterest) refusent la lecture automatique : MIA n'en tire aucune image.
- Les images arrivent quelques secondes après la réponse (des cadres gris les annoncent). Une image
  refusée laisse sa place à la suivante ; si les images n'arrivent pas, les cadres gris disparaissent et
  la fiche reste, sans image.
- L'image d'une page est son image d'aperçu, sauf si c'est le logo ou l'image par défaut du site ;
  sinon, l'image de son contenu qui montre le sujet de la page (logos, icônes, images de menu et
  petites images écartés).
- Une image ne vient que de la page que la fiche désigne : jamais d'une autre page du même site.
- Une image d'un autre site écrite dans le texte de la réponse reste masquée jusqu'à votre clic sur
  **Afficher** : par sécurité, une réponse ne fait jamais contacter un site par votre navigateur sans
  vous. MIA montre donc ses images dans la fiche.
- Pas de fiche avec **Gemini** (recherche Google) ni **Mistral**, en conversation vocale, dans une
  tâche programmée ou une étape de workflow.
- Copier ou exporter la réponse transforme la fiche en « Titre — sous-titre », la liste des repères et
  « Source : adresse ». Les images ne sont pas copiées.

## Lire une page précise

Collez l'adresse dans votre message : *« résume https://exemple.fr/article »*. MIA lit la page — ou le
PDF en ligne — et répond d'après son contenu réel ; la ligne **Lecture d'une page web** l'indique dans
la pile d'actions. Une très longue page se lit partie par partie.

MIA ne lit que les **pages publiques** : une page qui demande une connexion, une adresse de réseau
interne (intranet, serveur de l'entreprise) ou un fichier de plus de 5 Mo est refusé, et MIA vous le
dit. Éteindre la Recherche Internet éteint aussi la lecture de pages.

## Cas particuliers

- **Éteindre la recherche** : décochez la ligne dans le menu **+**. Allumée, elle apparaît (un
  globe) dans la pastille des sources actives, à côté du bouton **+**, avec vos connecteurs ; éteinte,
  le globe disparaît. Utile pour une question où seul le contenu de vos documents compte.
- **Un modèle qui ne sait pas chercher** le dit : il indique qu'il n'a pas pu vérifier en ligne,
  plutôt que d'inventer.
- **Gemini** ne cherche pas sur Internet dans une tâche programmée ni dans un workflow : voir
  [Programmer une tâche](../conversations/programmer-une-tache.md).
- **Regénérer** une réponse rejoue toute la demande : si la Recherche Internet est allumée, MIA peut
  chercher de nouveau (et cette recherche est décomptée).
- **Le coût** : chaque recherche réellement effectuée est décomptée à part, en plus de la réponse.

## En cas de problème

| Ce qui arrive | Quoi faire |
|---|---|
| La ligne **Recherche Internet** n'apparaît pas | Votre administrateur l'a masquée pour l'organisation. |
| MIA répond sans chercher une information récente | Vérifier que la ligne est allumée et que le bandeau affiche **✓ Internet** ; sinon changer de modèle. |
| Pas de fiche illustrée sur une réponse | La question ne portait pas sur une chose précise, le modèle est Gemini ou Mistral, ou votre organisation a coupé la lecture des pages citées. |
| Une fiche sans photo, ou avec une photo qui ne montre pas le sujet | Commons n'a pas de photo libre de ce sujet. Demandez-la en précisant le nom exact (« montre-moi des photos de la tour Eiffel la nuit »). |
| MIA refuse de lire une adresse | La page est privée, interne ou trop lourde : copiez son texte dans le message, ou joignez le fichier. |
