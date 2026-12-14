# PluginCalendar

Extension WordPress faite maison pour remplacer *The Events Calendar* : elle importe le calendrier Outlook (fichier `.ics` ou URL publiée synchronisée automatiquement) et l'affiche avec un shortcode compatible Elementor.

## Fonctions

- **Événements** : type de contenu « Événements » qui s'édite comme un article (titre, description, image, catégories, date, heure, lieu, lien).
- **Catégories de couleur** : chaque catégorie a une couleur, une couleur de texte (automatique par défaut), une priorité et des **mots-clés de détection**. À l'import, un événement dont le titre contient un mot-clé (mot entier, sans tenir compte des majuscules ni des accents) reçoit la catégorie. Exemple : le mot-clé `FR` classe « FR - Excel » et « FR-WordPress-AS » dans *Formation*, mais pas « Frais ». Une catégorie Outlook du même nom fonctionne aussi.
- **Import** (PluginCalendar › Importer) :
  - fichier `.ics` téléversé ;
  - URL ICS publiée d'Outlook, synchronisée par WP-Cron (15 min à 1 jour) avec un bouton « Synchroniser maintenant ».
- **Pas de doublons** : chaque occurrence est identifiée par l'UID Outlook (et la date d'origine pour les récurrences). Un réimport met à jour ce qui a changé, ignore ce qui n'a pas bougé et peut mettre à la corbeille ce qui a été supprimé dans Outlook.
- **Récurrences** : règles Outlook quotidiennes, hebdomadaires, mensuelles (ex. 2e mardi, dernier vendredi) et annuelles, avec exceptions (`EXDATE`), occurrences modifiées ou annulées (`RECURRENCE-ID`). L'heure reste la même au changement d'heure.
- **Protection** : cochez « Protéger » sur un événement pour que les synchros ne le modifient plus. Un événement supprimé à la main n'est pas recréé.
- **Affichage** `[calendrier]` :
  - vue Mois comme sur la maquette, bouton de vue pour passer en Semaine ou Liste ;
  - sélecteur de mois en cliquant sur le titre ;
  - popup au clic (date, lieu, catégories, description, bouton « Ajouter à mon agenda ») ;
  - **mobile** : mini-calendrier avec points + liste des événements du jour sélectionné, navigation « ‹ Nov · Ce mois-ci · Janv › » ;
  - légende des catégories cliquable pour filtrer.
- **Liste** `[prochains_evenements nombre="5"]` pour une page d'accueil.

## Installation

1. Téléchargez le zip de ce dépôt (ou lancez `bin/build-zip.sh`), puis Extensions › Ajouter › Téléverser.
2. Activez **PluginCalendar**.
3. PluginCalendar › Catégories : créez vos catégories (ex. *Formation* avec le mot-clé `FR`, *Pratique libre* avec `Pratique libre`) et leurs couleurs.
4. PluginCalendar › Importer : collez l'URL ICS publiée d'Outlook (ou importez un fichier).
5. Dans Elementor, ajoutez un widget **Code court** avec `[calendrier]`.
6. Quand tout est bon, désactivez *The Events Calendar*.

### Publier le calendrier dans Outlook

Outlook sur le web › Paramètres › Calendrier › Calendriers partagés › **Publier un calendrier** › choisissez le calendrier et « Peut afficher tous les détails » › Publier › copiez le **lien ICS**. Les liens `webcal://` sont acceptés.

## Mises à jour

À partir de la 1.2.0, le plugin vérifie toutes les 6 heures la dernière *release* publiée sur ce dépôt GitHub. Quand une version plus récente existe, WordPress la propose dans **Extensions** et **Tableau de bord › Mises à jour**, comme un plugin officiel : un clic sur « Mettre à jour » suffit. Les événements, catégories, sources et réglages sont conservés. Vous pouvez aussi activer les mises à jour automatiques sur la ligne du plugin, ou forcer une vérification avec le lien « Vérifier les mises à jour ».

Pour publier une version : augmenter `Version` et `PCAL_VERSION` dans `calendrier-maison.php`, puis fusionner sur `main`. Le workflow `.github/workflows/release.yml` crée alors la release `vX.Y.Z` avec `plugincalendar.zip` attaché.

## Options du shortcode

```
[calendrier categories="formation,pratique-libre" vue="mois|semaine|liste" legende="oui|non" mobile="oui|non"]
[prochains_evenements nombre="5" categories="formation" jours="365"]
```

`[pcal_calendrier]` est un alias si un autre plugin utilise déjà `[calendrier]`.

## Assistant de configuration

À la première activation, un assistant en 4 étapes s'ouvre : catégories, source Outlook (lien ou fichier), apparence, intégration dans Elementor. Il reste accessible dans PluginCalendar › Assistant.

## Réglages (PluginCalendar › Réglages)

Réglages rangés en onglets (Affichage, Couleurs, Import et synchro, Avancé, Outils) avec un aperçu du calendrier qui suit les modifications avant l'enregistrement.

Vue par défaut, premier jour de la semaine, format des heures, couleurs (sans catégorie, accent), plage horaire de la vue semaine, week-ends, légende, bouton « Ajouter à mon agenda », pages publiques par événement, seuil de l'affichage mobile, couleur des points mobiles, période importée (mois passés / à venir), fréquence de synchro, catégorie par défaut, portée des mots-clés, mots à exclure, événements privés ignorés, corbeille des événements supprimés dans Outlook, vidage du cache, suppression des données à la désinstallation.

Outils : réappliquer les mots-clés à tous les événements, mettre à la corbeille les événements importés.

## Cache et WP-Cron

- Les événements sont chargés par `/wp-json/pcal/v1/events` (public, sans nonce). La page reste donc cachable par **WP Fastest Cache** sans jeton expiré. Les réponses sont mises en cache côté serveur et invalidées à chaque modification.
- Après un import qui change des événements, le cache de WP Fastest Cache est vidé (désactivable).
- Si une minification/combinaison JS casse l'affichage, excluez `calendrier-maison/assets/` de la combinaison.
- Les pages servies depuis le cache ne déclenchent pas WP-Cron. Pour une synchro régulière, l'idéal est une tâche cron d'hébergeur qui appelle `https://votre-site/wp-cron.php` toutes les 15 minutes.

## Tests

Sur un WordPress **de test** (le script crée et supprime des événements) :

```
php tests/run-tests.php /chemin/vers/wordpress
```

53 vérifications : règles de récurrence, mots-clés, fuseaux Outlook, doublons, mises à jour, protection, corbeille, API et shortcodes.

## Structure

```
calendrier-maison.php          chargement
includes/
  class-pcal-ics-parser.php    lecture ICS (lignes repliées, paramètres, dates)
  class-pcal-rrule.php         dépliage des récurrences
  class-pcal-timezones.php     fuseaux Windows (Outlook) → IANA
  class-pcal-importer.php      import, doublons, corbeille
  class-pcal-sources.php       URL synchronisées + WP-Cron
  class-pcal-admin-import.php  page Importer
  class-pcal-settings.php      page Réglages + outils
  class-pcal-post-types.php    type de contenu et taxonomie
  class-pcal-categories.php    couleurs, mots-clés, détection
  class-pcal-event-admin.php   écran d'édition et colonnes
  class-pcal-rest.php          API publique
  class-pcal-shortcodes.php    shortcodes
assets/js/calendar.js          affichage (bureau + mobile + popup)
assets/vendor/fullcalendar/    FullCalendar 6.1.22 (licence MIT)
```

## Limites connues

- Règles de récurrence horaires (`BYHOUR`, `FREQ=HOURLY`) non gérées : Outlook ne les produit pas.
- Les fuseaux horaires sont reconnus par leur nom (noms Windows d'Outlook ou IANA) ; un nom inconnu prend le fuseau du site.

## Licence

GPL-2.0-or-later. FullCalendar est sous licence MIT (voir `assets/vendor/fullcalendar/LICENSE.md`).
