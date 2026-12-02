# Charte graphique EZStudio Plateforme

Source de vérité : `shared/assets/css/ezs-tokens.css` (design tokens mutualisés) + `apps/ezs_lab/templates/base.html.twig`. Toute évolution passe par les tokens, jamais de couleur en dur dans un template.

## 1. Couleurs

### 1.1 Items / onglets (couleur = identité de la page)
| Onglet | Token | Valeur |
|---|---|---|
| Profile | `--ezs-item-profile` | `#0ea5e9` (ciel) |
| Stems | `--ezs-item-stems` | `#3b82f6` (bleu) |
| Chords | `--ezs-item-chords` | `#f59e0b` (ambre) |
| Lyrics | `--ezs-item-lyrics` | `#a855f7` (violet) |

Règle : **l'icône d'une page prend la couleur de son onglet** (ex. page Profile → icône bleue `ezs-icon-profile.svg`).

### 1.2 Phases
| Phase | Token | Valeur |
|---|---|---|
| Analyse | `--ezs-phase-analyse` | `#10b981` (vert) |
| Expertise | `--ezs-phase-expertise` | `#ec4899` (rose) |

### 1.3 États (convention générale, queued/running/done/failed)
| État | Token | Valeur | Usage |
|---|---|---|---|
| `queued` / waiting | `--ezs-state-waiting` | `#64748b` gris | demande faite, en file |
| `running` / progressing | `--ezs-state-progressing` | `#2563eb` bleu | traitement en cours |
| `done` / ok | `--ezs-state-ok` | `#16a34a` vert | terminé avec succès |
| `failed` / ko | `--ezs-state-ko` | `#dc2626` rouge | échec |
| `cancelled` | `--ezs-state-cancelled` | `#475569` gris foncé | annulé |
| `cancelling` | `--ezs-state-cancelling` | `#d97706` ambre | annulation en cours |

Badges associés : `.ezs-badge--state-*` (mêmes palettes, fond rgba 0.22–0.24 + bordure).

## 2. Composants

- **Badge** : `.ezs-badge` + modificateur `--<item|phase|state>` ; pastille 999px, texte 0.76rem/600.
- **Bouton primaire** : plein, texte sombre sur fond clair ; **secondaire** : `.secondary` (bordure seule). Le bouton d'action principale d'une carte est le premier, à gauche.
- **Carte** : fond `--card` (`#1c1f24`), bordure `--line` (`#2c3138`), rayon 8px.
- **Tableau** : `.prof-tbl`, `table-layout:fixed` quand des largeurs sont fixées (colgroup obligatoire).
- **Barre de progression** : `progress` 8px, fond `#263444`, valeur `--acc` (`#6387af`) ; **couleur selon l'état** via `data-st` (voir §3).

## 3. Icônes animées et progression (convention état)

Icônes : SVG dans `shared/assets/img/ezs-icon-<item>.svg` — **même visuel réseau de neurones partout**, seule la palette change (3 teintes de la couleur de l'onglet). Animations internes au SVG (nœuds qui pulsent en cascade + arêtes qui s'illuminent) : utilisables en `<img>` sans JS. Aperçu : `/shared/img/icons-preview.html`.

Affichage icône + barre de progression :

| État | Icône | Barre |
|---|---|---|
| `none` | masquée | masquée |
| `queued` | visible (animée) | visible, à 0 |
| `running` | visible (animée) | visible, avance par paliers |
| `done` | **masquée** | **masquée** |
| `failed` / `cancelled` | masquée | masquée, texte d'erreur |

L'icône se place **à gauche de la barre de progression** (flex row, gap 8px).

## 4. Typographie & thème

- Police : `system-ui, sans-serif` ; fond `--bg` `#14161a` ; texte `--txt` `#e8e8e8` ; muet `--muted` `#9aa3ad` ; accent `--acc` `#6387af`, `--acc2` `#9bcaff`.
- Tailles : titre de carte 12–16px, tableaux 12px, meta/notes 11px.

## 5. Navigation & en-têtes

- **Nav principale** : `.main-nav` en flex (gap 7px) ; liens = onglets, bordure `#464c54`, rayon 4px ; l'onglet actif a sa couleur d'item (bordure inférieure 3px + fond rgba de la couleur, cf. `ezs-tokens.css`) et `aria-current="page"`.
- **En-tête de carte** : `.prof-bar` — flex, `justify-content:space-between`, min-height 30px : à gauche le badge de phase (`2 · Analyse`, `3 · Expertise`) + `<h2>` inline ; à droite `.prof-actions` (boutons, sélecteurs, badges de run).
- **Barre de progression de carte** : `.prof-prog-box` — ligne d'état (`.meta`, `justify-content:space-between`) puis `progress` pleine largeur (voir §2 et §3 pour les états).

## 6. Dialogues (jQuery UI)

Toutes les boîtes de dialogue passent **exclusivement** par `EZS.ui.dialog` (voir `docs/ui-dialog-standard.md`) : origine user explicite, confirmation destructive explicite, annulation sûre, pas de vol de focus. CSS : `/shared/css/ezs-dialog.css`. Ne jamais instancier `$(...).dialog()` directement dans une page.

## 7. Règles de nommage

- Assets partagés : `shared/assets/{css,img,js}` servis via le symlink `public/shared/…`.
- Icônes : `ezs-icon-<item>.svg` ; CSS d'animation : `shared/assets/css/ezs-spark.css`.
- Toute nouvelle couleur doit d'abord entrer dans `ezs-tokens.css`.
