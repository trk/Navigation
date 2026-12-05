# Aegean Voyages Real-World Navigation Example Pack

This starter pack defines the production navigation architecture for **Aegean Voyages** (`https://aegeanvoyages.example`): a 3-level header mega-menu (`main.yaml`) and a multi-column footer menu (`footer.yaml`), plus a portable JSON tree bundle and ProcessWire template rendering recipes.

## Included Files

- `main.yaml`: Version-controlled header menu schema (`maxDepth: 3`, `cacheTtl: 3600`, multi-language `subtitle` and `badge_text` custom node fields).
- `footer.yaml`: Version-controlled footer menu schema (`maxDepth: 2`, `cacheTtl: 7200`, `column_group` segmented selector and `rel_nofollow` toggle).
- `navigation-seed.json`: Portable JSON bundle ready for `php vendor/bin/wire navigation:import`.
- `render-navigation.php`: ProcessWire template snippet showing preset rendering, inline SVG icons, custom tree traversal, and Schema.org `BreadcrumbList` output.

## Quick Setup

1. Copy `main.yaml` and `footer.yaml` into `site/navigation/`:

```bash
cp site/modules/Navigation/examples/real-world/main.yaml site/navigation/main.yaml
cp site/modules/Navigation/examples/real-world/footer.yaml site/navigation/footer.yaml
```

2. Validate and import the JSON bundle:

```bash
php vendor/bin/wire navigation:import site/modules/Navigation/examples/real-world/navigation-seed.json --dry-run --json
php vendor/bin/wire navigation:import site/modules/Navigation/examples/real-world/navigation-seed.json --mode=upsert --json
```

3. Verify registered menus and node counts:

```bash
php vendor/bin/wire navigation:list --json
```
