# Changelog

Toutes les évolutions notables de `fern/core` sont notées ici. Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et les versions suivent [Semantic Versioning](https://semver.org/lang/fr/).

Convention : chaque breaking change a son entrée sous « Breaking changes », avec la marche à suivre pour migrer. Une version qui contient un breaking change est une version majeure.

## [Non publié] (prochaine version : 3.0.0)

### Breaking changes

- Une action refusée par un attribut (`#[Nonce]` absent, invalide ou expiré, capacité manquante de `#[RequireCapabilities]`, attribut introuvable) répond désormais **403 `Forbidden`** au lieu de 404 ; une action inconnue ou refusée par le filtre `fern:core:action:can_run` reste en 404. En développement, ces réponses sont un JSON `{code, message, action, controller, actions}` qui dit pourquoi ; en production, le corps reste `Not Found` ou `Forbidden`, sans détail. Le journal d'un échec de nonce nomme le nonce attendu. Migration : dans le code front qui teste `error.status === 404` après `callAction()` pour détecter un nonce périmé ou un droit manquant, testez `403`.

### Sécurité

- Un nom de vue ne peut plus désigner qu'une vue du dossier des vues. Le moteur Remote n'accepte que lettres, chiffres, `-`, `_` et `/` ; le moteur Vanilla refuse un nom absolu, un nom contenant `..` et un fichier situé hors de son dossier ; un bloc Gutenberg dont le nom de vue sort de ce format n'est pas rendu et un avertissement est journalisé. Un nom refusé lève une `InvalidArgumentException` : renommez la vue avec ces caractères.
- Une action qui porte un attribut dont la classe est introuvable (souvent un `use` oublié) est refusée à chaque appel ; en développement, l'analyse des contrôleurs lève une erreur qui nomme la classe et le `use` à ajouter. `#[RequireCapabilities([])]` refuse aussi l'action (et lève une erreur en développement) : nommez au moins une capacité. Les gestionnaires de `#[Nonce]` et `#[RequireCapabilities]` ne peuvent plus être retirés par le filtre `fern:core:controller:attribute_handlers`. Les attributs existants sans gestionnaire (`#[\Override]`, vos propres attributs) restent acceptés.

### Performance

### Corrections

### Ajouts

- `composer.json` déclare la version minimale de PHP réellement exigée : 8.2.
- Ce fichier.
