# Changelog

Toutes les évolutions notables de `fern/core` sont notées ici. Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et les versions suivent [Semantic Versioning](https://semver.org/lang/fr/).

Convention : chaque breaking change a son entrée sous « Breaking changes », avec la marche à suivre pour migrer. Une version qui contient un breaking change est une version majeure.

## [Non publié] (prochaine version : 3.0.0)

### Breaking changes

- Une action refusée par un attribut (`#[Nonce]` absent, invalide ou expiré, capacité manquante de `#[RequireCapabilities]`, attribut introuvable) répond désormais **403 `Forbidden`** au lieu de 404 ; une action inconnue ou refusée par le filtre `fern:core:action:can_run` reste en 404. En développement, ces réponses sont un JSON `{code, message, action, controller, actions}` qui dit pourquoi ; en production, le corps reste `Not Found` ou `Forbidden`, sans détail. Le journal d'un échec de nonce nomme le nonce attendu. Migration : dans le code front qui teste `error.status === 404` après `callAction()` pour détecter un nonce périmé ou un droit manquant, testez `403`.
- `#[CacheReply]` sans `varyBy` ne met plus en cache la réponse d'un visiteur non connecté : l'action s'exécute à chaque appel d'un invité. Les utilisateurs connectés gardent chacun leur réponse en cache, et une action avec `varyBy` reste en cache pour tous. Nouvelle option `sharedByGuests: true` : une seule réponse en cache, partagée par tous les invités (le comportement de la 2.x). Migration : pour chaque action publique sans `varyBy` dont la réponse est la même pour tous les invités (aucune donnée de session, de cookie, de panier, de devise ni de langue choisie par le visiteur), écrivez `#[CacheReply(ttl: …, sharedByGuests: true)]` ; ne mettez pas l'option sur une action dont la réponse dépend du visiteur. Sans changement, ces actions restent correctes mais s'exécutent à chaque appel d'un invité.
- En production, `Logger` n'écrit plus que les messages `warning` et `error` ; en développement (`Fern::isDev()`), il écrit tout, comme avant. Nouvelle clé de configuration `core.logger.level` (`debug`, `info`, `warning` ou `error`) : les messages sous ce niveau ne sont pas écrits. Migration : pour garder vos `Logger::info()` et `Logger::debug()` en production, ajoutez `'core' => ['logger' => ['level' => 'debug']]` (ou `'info'`) à `Fern::defineConfig()`.
- `File::upload()` refuse un fichier qui n'est pas arrivé par un envoi HTTP (`FileHandlingError` « File was not uploaded through HTTP. »), y compris un `new File(...)` construit autour d'un fichier déjà présent sur le serveur. Les envois multipart en POST, PUT et PATCH passent toujours. Migration : pour copier un fichier du serveur dans les médias, utilisez `wp_upload_bits()` ou `media_handle_sideload()` de WordPress.

### Sécurité

- Un nom de vue ne peut plus désigner qu'une vue du dossier des vues. Le moteur Remote n'accepte que lettres, chiffres, `-`, `_` et `/` ; le moteur Vanilla refuse un nom absolu, un nom contenant `..` et un fichier situé hors de son dossier ; un bloc Gutenberg dont le nom de vue sort de ce format n'est pas rendu et un avertissement est journalisé. Un nom refusé lève une `InvalidArgumentException` : renommez la vue avec ces caractères.
- Une action qui porte un attribut dont la classe est introuvable (souvent un `use` oublié) est refusée à chaque appel ; en développement, l'analyse des contrôleurs lève une erreur qui nomme la classe et le `use` à ajouter. `#[RequireCapabilities([])]` refuse aussi l'action (et lève une erreur en développement) : nommez au moins une capacité. Les gestionnaires de `#[Nonce]` et `#[RequireCapabilities]` ne peuvent plus être retirés par le filtre `fern:core:controller:attribute_handlers`. Les attributs existants sans gestionnaire (`#[\Override]`, vos propres attributs) restent acceptés.
- `#[CacheReply]` : deux jeux de valeurs `varyBy` différents ne partagent plus jamais une entrée de cache (la clé est le SHA-256 de leur JSON ; `"7"` et `7` sont donc deux entrées). Seule une réponse 2xx est mise en cache : une réponse en erreur est envoyée mais pas gardée. L'en-tête `Set-Cookie` n'est jamais stocké : une réponse rejouée depuis le cache n'en porte pas, y compris une entrée écrite par une version précédente. Une valeur `varyBy` que JSON ne sait pas encoder fait exécuter l'action sans cache. Rien à changer dans vos actions ; les entrées `varyBy` déjà en cache sont simplement recalculées.
- La détection du plan de site ne regarde que le chemin de l'URL. Avant, un paramètre comme `?x=sitemap.xml` faisait sauter le routage de Fern : une archive désactivée (auteur, étiquette, date…) répondait 200 au lieu de 404, ce qui confirmait qu'un auteur existe, et une page normale répondait 200 avec un corps vide.
- `applyCoupon` (`WooCartActions`) accepte 10 codes refusés par session WooCommerce sur 10 minutes ; au-delà, l'action répond 429 « Too many coupon attempts. Please try again later. » sans essayer le code. Seuls les codes refusés comptent. Filtres `fern:woo:coupon_attempt_limit` (`0` désactive la limite) et `fern:woo:coupon_attempt_window` (en secondes). Le compte vit dans la session : un client qui jette ses cookies repart de zéro, limitez aussi par adresse IP au proxy.
- Le dossier des journaux est créé en `0750` au lieu de `0777` (un dossier existant garde ses droits).
- Le contrôleur généré par `wp fern:controller create` renvoie du JSON (`{"message": "Hello, …!"}`) au lieu d'insérer l'entrée du visiteur dans une réponse HTML. Les contrôleurs déjà générés ne changent pas : vérifiez que les vôtres ne renvoient plus `new Reply(200, "Hello, {$greeting}!")`.

### Performance

- Actions panier de `WooCartActions` : chaque action calcule les totaux une seule fois, livraison et frais compris (le changement de quantité calculait deux fois les totaux et trois fois la livraison et les frais). La réponse lit une seule fois les variations d'un produit variable présent sur plusieurs lignes, et charge les images de toutes les lignes en une requête. Le JSON renvoyé ne change pas. Sur wooPlastiform (3 lignes, dont deux variations d'un produit à 11 variations) : médiane serveur de `getCartContents` de 283 à 192 ms, `updateCartItemQuantity` de 289 à 191 ms, `batchAddToCart` de 294 à 199 ms ; avec une adresse de livraison, `updateCartItemQuantity` passe de 307 à 199 ms, 1 calcul de livraison au lieu de 3 et 11 requêtes SQL au lieu de 19. L'essentiel vient des variations lues une seule fois : un panier sans deux lignes d'un même produit variable ne gagne que le calcul en double, quelques millisecondes.

### Corrections

- `updateCartItemQuantity` (et `updateCartItem` sans nouvelle variation) applique les règles du panier WooCommerce : un produit vendu à l'unité ne passe plus à 2, et le filtre `woocommerce_update_cart_validation` peut refuser la quantité. Le refus répond 400 avec la raison dans `message` (la notice WooCommerce en texte brut) et la ligne garde sa quantité. `addToCart` calcule maintenant ses totaux comme les autres actions, filtre `fern:woo:should_calculate_taxes` compris.

### Ajouts

- `composer.json` déclare la version minimale de PHP réellement exigée : 8.2.
- Ce fichier.
