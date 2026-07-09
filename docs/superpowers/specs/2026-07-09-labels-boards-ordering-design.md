# Spec — Ordre manuel des étiquettes & ordre des tableaux par utilisateur

Date : 2026-07-09 · Repo : fork de nextcloud/deck · Branche de dev : `feat/labels-boards-ordering` (base `main`)
Déploiement cible : instance perso NC 34 / Deck 1.18.2.1 (backport branche `fix/attachment-ocs-routes-1.18`) puis PRs upstream.

## Contexte

Sur un tableau Deck partagé, les étiquettes s'affichent dans leur ordre de création — impossible de contrôler laquelle apparaît en premier sur les cartes. Et la barre latérale trie les tableaux alphabétiquement (codé en dur dans `AppNavigationBoardCategory.vue`), sans ordre personnalisable.

Rappel : la couleur de fond des cartes existe déjà (menu ⋮ de la carte → « Change card color », colonne `color` sur `deck_cards` depuis mars 2026). Aucun travail à faire, hors bug #8131 (voir bonus).

## Feature A — Ordre manuel des étiquettes (par tableau)

**Comportement** : dans l'onglet Étiquettes de la barre latérale du tableau, les utilisateurs avec permission de gestion glissent-déposent les étiquettes. L'ordre s'applique partout où des étiquettes du tableau s'affichent : badges sur les cartes du board, sélecteur d'étiquettes d'une carte, menu de filtre. Défaut (aucun réordonnancement jamais fait) : ordre actuel (par id, équivalent création).

**Données** : colonne `order` (int, nullable, défaut NULL) sur la table `deck_labels`. Migration `Version11003Date20260709000000` (master ; la même classe est backportée sur la branche 1.18 — risque théorique de collision de numéro avec un futur upstream, accepté et documenté).

**Backend** :
- `Db\Label` : propriété `$order` + type int + `jsonSerialize` (champ additif dans l'API — clients mobiles/desktop non cassés, ils ignorent le champ).
- `LabelService::reorder(int $boardId, int[] $labelIds)` : vérifie `PERMISSION_MANAGE`, réécrit `order` = position dans la liste (0..n). Les ids absents de la liste gardent leur `order` (ou NULL → fin de liste).
- Tri de lecture : les endpoints qui renvoient les labels d'un board les trient par `order` NULLS LAST puis `id`.
- Routes : `PUT /boards/{boardId}/labels/reorder` sur les deux surfaces qui exposent déjà le CRUD des labels : page route interne (utilisée par le frontend) et API REST `/api/v1.x` (`LabelApiController`, pour cohérence). **Ajout d'API à signaler dans la PR.**

**Frontend** :
- `TagsTabSidebar.vue` : wrapper `vue-smooth-dnd` (`Container`/`Draggable`, déjà utilisés pour cartes/colonnes), poignée de drag, dispatch `reorderLabels` (optimiste, rollback si erreur).
- Helper de tri commun `sortLabels(labels)` (order NULLS LAST, puis id) appliqué dans : badges de `CardItem`, sélecteur d'étiquettes de la carte, filtre du board, onglet Étiquettes.

**Cas limites** : suppression d'étiquette → trous dans `order`, sans effet (tri stable). Nouvelle étiquette → `order = max+1` si un ordre existe, sinon NULL. Clone de board : copier `order` avec les labels si le clone copie les labels (à vérifier au plan).

## Feature B — Ordre des tableaux par utilisateur

**Comportement** : drag & drop des tableaux dans la section « Tous les tableaux » de la barre latérale. Ordre propre à chaque utilisateur. Tableaux absents de l'ordre enregistré (nouveaux, partagés récemment) : fin de liste, alphabétique. La section Archivés reste alphabétique (hors scope).

**Données** : aucune migration. Préférence utilisateur `boardOrder` = JSON `[boardId, ...]` stockée via `ConfigService` (`setUserValue`, nouveau `case 'boardOrder'`), exposée dans le state initial config comme les autres réglages user et modifiable via l'endpoint config existant (`POST /config/{key}`).

**Frontend** :
- `AppNavigationBoardCategory.vue` : `boardsSorted` = ordre perso puis alphabétique pour le reste ; drag & drop (`vue-smooth-dnd`) qui sauvegarde la liste complète des ids affichés.
- Nettoyage paresseux : ids inconnus (tableaux supprimés/quittés) ignorés au tri et purgés à la prochaine sauvegarde.

**Permissions** : préférence 100 % personnelle, aucun impact sur les autres membres ni sur les données du board.

## Bonus (inclus) — Fix upstream #8131

`CardService`/contrôleurs : une mise à jour de carte qui **omet** le champ `color` ne doit plus effacer la couleur. Sémantique : champ absent → couleur inchangée ; champ explicitement vide/null → couleur effacée. Test unitaire couvrant les deux cas. (Protège les couleurs de cartes que l'équipe du user va utiliser, notamment contre les clients mobiles qui n'envoient pas ce champ.)

## Livraison

1. Dev + tests sur `feat/labels-boards-ordering` (base main).
2. PRs upstream séparées : (a) label ordering, (b) board ordering, (c) fix #8131 — le commit de cette spec ne part pas dans les PRs (branches PR propres par cherry-pick).
3. Backport des trois sur la branche `fix/attachment-ocs-routes-1.18` → build → déploiement instance perso → bump **atomique** `1.18.2.2` (sed info.xml + `occ upgrade` dans la même commande ; la migration `deck_labels.order` s'exécute là).

## Tests

- PHPUnit : `LabelServiceTest::testReorder` (+ permissions refusées), `CardServiceTest` couleur omise/vidée. Exécutés par la CI upstream (pas de PHP local).
- Jest : helper `sortLabels` ; tri de `boardsSorted` (ordre perso + fallback alphabétique + ids inconnus).
- Manuel (instance perso) : drag étiquettes → ordre reflété sur badges/sélecteur/filtre + persistant après F5 ; drag tableaux → persistant, et inchangé pour l'autre compte utilisateur ; couleur de carte conservée après édition du titre via l'API.

## Hors scope

Tri des étiquettes côté clients mobiles (ils recevront `order` mais leur UI ne triera pas dessus tant qu'ils ne l'implémentent pas). Tri « intelligent » des tableaux (récence — issue upstream #7871). Ordre des sections de la barre latérale.
