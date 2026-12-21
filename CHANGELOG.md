# Changelog

Toutes les évolutions notables de `fern/core` sont notées ici. Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et les versions suivent [Semantic Versioning](https://semver.org/lang/fr/).

Convention : chaque breaking change a son entrée sous « Breaking changes », avec la marche à suivre pour migrer. Une version qui contient un breaking change est une version majeure.

## [Non publié] (prochaine version : 3.0.0)

### Breaking changes

### Sécurité

- Un nom de vue ne peut plus désigner qu'une vue du dossier des vues. Le moteur Remote n'accepte que lettres, chiffres, `-`, `_` et `/` ; le moteur Vanilla refuse un nom absolu, un nom contenant `..` et un fichier situé hors de son dossier ; un bloc Gutenberg dont le nom de vue sort de ce format n'est pas rendu et un avertissement est journalisé. Un nom refusé lève une `InvalidArgumentException` : renommez la vue avec ces caractères.

### Performance

### Corrections

### Ajouts

- `composer.json` déclare la version minimale de PHP réellement exigée : 8.2.
- Ce fichier.
