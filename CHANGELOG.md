# Changelog

Toutes les évolutions notables de `fern/core` sont notées ici. Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et les versions suivent [Semantic Versioning](https://semver.org/lang/fr/).

Convention : chaque breaking change a son entrée sous « Breaking changes », avec la marche à suivre pour migrer. Une version qui contient un breaking change est une version majeure.

## [Non publié] (prochaine version : 3.0.0)

### Breaking changes

- Une action refusée par un attribut (`#[Nonce]` absent, invalide ou expiré, capacité manquante de `#[RequireCapabilities]`, attribut introuvable) répond désormais **403 `Forbidden`** au lieu de 404 ; une action inconnue ou refusée par le filtre `fern:core:action:can_run` reste en 404. En développement, ces réponses sont un JSON `{code, message, action, controller, actions}` qui dit pourquoi ; en production, le corps reste `Not Found` ou `Forbidden`, sans détail. Le journal d'un échec de nonce nomme le nonce attendu. Migration : dans le code front qui teste `error.status === 404` après `callAction()` pour détecter un nonce périmé ou un droit manquant, testez `403`.
- `#[CacheReply]` sans `varyBy` ne met plus en cache la réponse d'un visiteur non connecté : l'action s'exécute à chaque appel d'un invité. Les utilisateurs connectés gardent chacun leur réponse en cache, et une action avec `varyBy` reste en cache pour tous. Nouvelle option `sharedByGuests: true` : une seule réponse en cache, partagée par tous les invités (le comportement de la 2.x). Migration : pour chaque action publique sans `varyBy` dont la réponse est la même pour tous les invités (aucune donnée de session, de cookie, de panier, de devise ni de langue choisie par le visiteur), écrivez `#[CacheReply(ttl: …, sharedByGuests: true)]` ; ne mettez pas l'option sur une action dont la réponse dépend du visiteur. Sans changement, ces actions restent correctes mais s'exécutent à chaque appel d'un invité.

### Sécurité

- Un nom de vue ne peut plus désigner qu'une vue du dossier des vues. Le moteur Remote n'accepte que lettres, chiffres, `-`, `_` et `/` ; le moteur Vanilla refuse un nom absolu, un nom contenant `..` et un fichier situé hors de son dossier ; un bloc Gutenberg dont le nom de vue sort de ce format n'est pas rendu et un avertissement est journalisé. Un nom refusé lève une `InvalidArgumentException` : renommez la vue avec ces caractères.
- Une action qui porte un attribut dont la classe est introuvable (souvent un `use` oublié) est refusée à chaque appel ; en développement, l'analyse des contrôleurs lève une erreur qui nomme la classe et le `use` à ajouter. `#[RequireCapabilities([])]` refuse aussi l'action (et lève une erreur en développement) : nommez au moins une capacité. Les gestionnaires de `#[Nonce]` et `#[RequireCapabilities]` ne peuvent plus être retirés par le filtre `fern:core:controller:attribute_handlers`. Les attributs existants sans gestionnaire (`#[\Override]`, vos propres attributs) restent acceptés.
- `#[CacheReply]` : deux jeux de valeurs `varyBy` différents ne partagent plus jamais une entrée de cache (la clé est le SHA-256 de leur JSON ; `"7"` et `7` sont donc deux entrées). Seule une réponse 2xx est mise en cache : une réponse en erreur est envoyée mais pas gardée. L'en-tête `Set-Cookie` n'est jamais stocké : une réponse rejouée depuis le cache n'en porte pas, y compris une entrée écrite par une version précédente. Une valeur `varyBy` que JSON ne sait pas encoder fait exécuter l'action sans cache. Rien à changer dans vos actions ; les entrées `varyBy` déjà en cache sont simplement recalculées.

### Performance

### Corrections

### Ajouts

- `composer.json` déclare la version minimale de PHP réellement exigée : 8.2.
- Ce fichier.
