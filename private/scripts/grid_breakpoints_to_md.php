<?php

/**
 * @file
 * Moves Bootstrap grids that use the sm, lg or xl breakpoints onto md.
 *
 * The CKEditor grid dialog (ckeditor_bs_grid) only offers Mobile (none/xs)
 * and Computer (md). Grids built earlier with sm, lg or xl lose their layout
 * when an editor opens Edit Grid and saves, because the dialog can't show
 * those settings. This moves each such layout onto md so the dialog shows and
 * keeps it:
 *
 *   <div class="row" data-row-sm="8_4" ...> + <div class="col-sm-8">
 *   becomes
 *   <div class="row" data-row-md="8_4" data-row-sm="none" ...> + <div class="col-md-8">
 *
 * Columns that used to sit side by side from 576px (sm) or 992px (lg) now do
 * so from 768px (md). Grids that already have an md layout just lose the
 * extra breakpoints. Mobile settings (data-row-none, col-12 etc.) are kept.
 *
 * Fixes the published and latest (draft) revisions of each node, and the
 * paragraph revisions they use, in place (no new revision). Lists every value
 * it changes so the pages can be checked afterwards.
 *
 * Usage (dry run first, then apply):
 *   ddev drush php:script private/scripts/grid_breakpoints_to_md.php
 *   ddev drush php:script private/scripts/grid_breakpoints_to_md.php -- apply
 */

use Drupal\Core\Entity\FieldableEntityInterface;

$apply = in_array('apply', $extra ?? [], TRUE);
$moved_breakpoints = ['sm', 'lg', 'xl', 'xxl'];

/**
 * Returns [start, end] offsets of each <div class="bs_grid"> element.
 */
$grid_spans = function (string $html): array {
  $spans = [];
  $offset = 0;
  while (preg_match('#<div\b[^>]*\bclass="[^"]*\bbs_grid\b[^"]*"[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
    $start = $m[0][1];
    $depth = 0;
    $pos = $start;
    while (preg_match('#<div\b[^>]*>|</div\s*>#i', $html, $t, PREG_OFFSET_CAPTURE, $pos)) {
      $depth += str_starts_with(strtolower($t[0][0]), '</') ? -1 : 1;
      $pos = $t[0][1] + strlen($t[0][0]);
      if ($depth === 0) {
        break;
      }
    }
    $spans[] = [$start, $pos];
    $offset = $pos;
  }
  return $spans;
};

/**
 * Moves one grid's sm/lg/xl layout onto md. Returns the new grid HTML.
 */
$convert_grid = function (string $grid, array &$notes) use ($moved_breakpoints): string {
  if (!preg_match('#<div\b[^>]*\bclass="[^"]*\brow\b[^"]*"[^>]*>#i', $grid, $row)) {
    return $grid;
  }
  $row_tag = $row[0];
  preg_match_all('/\bdata-row-(none|xs|sm|md|lg|xl|xxl)="([^"]*)"/', $row_tag, $a, PREG_SET_ORDER);
  $layout = [];
  foreach ($a as $x) {
    $layout[$x[1]] = $x[2];
  }
  $is_set = fn ($bp) => isset($layout[$bp]) && $layout[$bp] !== '' && $layout[$bp] !== 'none';
  $used = array_values(array_filter($moved_breakpoints, $is_set));
  if (!$used) {
    return $grid;
  }

  // Columns are the grid's col* divs.
  $columns = preg_match_all('#<div\b[^>]*\bclass="(?:[^"]*\s)?col(?:-[a-z0-9-]+)?(?:\s[^"]*)?"#i', $grid);
  $had_md = $is_set('md');
  $source = $had_md ? 'md' : $used[0];
  $md = $layout[$source];
  // Old single-value layouts ("equal") apply to every column.
  if (count(explode('_', $md)) === 1 && $columns > 1) {
    $md = implode('_', array_fill(0, $columns, $md));
  }

  $new_row_tag = $row_tag;
  foreach (array_merge($moved_breakpoints, ['md']) as $bp) {
    $value = $bp === 'md' ? $md : 'none';
    $new_row_tag = isset($layout[$bp])
      ? preg_replace('/\bdata-row-' . $bp . '="[^"]*"/', 'data-row-' . $bp . '="' . $value . '"', $new_row_tag)
      : preg_replace('/>$/', ' data-row-' . $bp . '="' . $value . '">', $new_row_tag);
  }
  $grid = str_replace($row_tag, $new_row_tag, $grid);

  // Column classes: col-sm-8 → col-md-8 (or dropped if md already set).
  $bp_pattern = implode('|', $moved_breakpoints);
  $grid = preg_replace_callback('#(<div\b[^>]*\bclass=")([^"]*)(")#i', function ($m) use ($bp_pattern, $had_md, $source) {
    $tokens = preg_split('/\s+/', trim($m[2]));
    if (!preg_grep('/^col(-|$)/', $tokens)) {
      return $m[0];
    }
    $new = [];
    foreach ($tokens as $token) {
      if (preg_match('/^col-(' . $bp_pattern . ')(-\d+)?$/', $token, $c)) {
        if ($had_md || $c[1] !== $source) {
          continue;
        }
        $token = 'col-md' . ($c[2] ?? '');
      }
      $new[$token] = TRUE;
    }
    return $m[1] . implode(' ', array_keys($new)) . $m[3];
  }, $grid);

  $notes[] = implode('+', $used) . ($had_md ? ' (md kept)' : '') . " → md \"$md\"";
  return $grid;
};

$convert = function (string $html, array &$notes) use ($grid_spans, $convert_grid): string {
  // Work from the end so earlier offsets stay valid; report in page order.
  $grid_notes = [];
  foreach (array_reverse($grid_spans($html)) as [$start, $end]) {
    $grid = substr($html, $start, $end - $start);
    $these = [];
    $html = substr_replace($html, $convert_grid($grid, $these), $start, $end - $start);
    array_unshift($grid_notes, ...$these);
  }
  array_push($notes, ...$grid_notes);
  return $html;
};

// Find nodes whose current or any later revision has a non-md breakpoint.
$db = \Drupal::database();
$node_ids = [];
$columns = $db->query("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME LIKE '%\\_value' AND (TABLE_NAME LIKE 'node\\_revision\\_\\_%' OR TABLE_NAME LIKE 'paragraph\\_revision\\_\\_%')")->fetchAll();
foreach ($columns as $col) {
  // (Drupal's query() treats [...] as identifier quoting, so no SQL regex
  // character classes: filter in PHP.)
  $ids = [];
  foreach ($db->query("SELECT entity_id, {$col->c} v FROM {$col->t} WHERE {$col->c} LIKE '%data-row-%'") as $r) {
    if (preg_match('/data-row-(sm|lg|xl|xxl)="(?!none")[^"]/', $r->v)) {
      $ids[$r->entity_id] = $r->entity_id;
    }
  }
  if (!$ids) {
    continue;
  }
  if (str_starts_with($col->t, 'node_')) {
    $node_ids = array_merge($node_ids, $ids);
    continue;
  }
  // Walk paragraphs up to their node.
  foreach ($ids as $pid) {
    $type = 'paragraph';
    $id = $pid;
    while ($type === 'paragraph' && $id) {
      $parent = $db->query('SELECT parent_type, parent_id FROM {paragraphs_item_field_data} WHERE id = :id LIMIT 1', [':id' => $id])->fetchObject();
      [$type, $id] = $parent ? [$parent->parent_type, $parent->parent_id] : [NULL, NULL];
    }
    if ($type === 'node' && $id) {
      $node_ids[] = $id;
    }
  }
}
$node_ids = array_unique($node_ids);
sort($node_ids);

$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$paragraph_storage = \Drupal::entityTypeManager()->getStorage('paragraph');

/**
 * Collects paragraph revisions referenced by an entity, recursively.
 */
$collect = function (FieldableEntityInterface $entity, array &$found) use (&$collect, $paragraph_storage): void {
  foreach ($entity->getFields() as $field) {
    if ($field->getFieldDefinition()->getType() !== 'entity_reference_revisions') {
      continue;
    }
    foreach ($field as $item) {
      $rid = $item->target_revision_id;
      if ($rid && !isset($found[$rid]) && ($p = $paragraph_storage->loadRevision($rid))) {
        $found[$rid] = $p;
        $collect($p, $found);
      }
    }
  }
};

/**
 * Converts an entity revision's text fields; returns TRUE if anything changed.
 */
$fix_entity = function (FieldableEntityInterface $entity, string $label) use ($convert): bool {
  $changed = FALSE;
  foreach ($entity->getFields() as $name => $field) {
    if (!in_array($field->getFieldDefinition()->getType(), ['text', 'text_long', 'text_with_summary'], TRUE)) {
      continue;
    }
    foreach ($field as $delta => $item) {
      if ($item->value === NULL || !str_contains($item->value, 'data-row-')) {
        continue;
      }
      $notes = [];
      $new = $convert($item->value, $notes);
      if ($new !== $item->value) {
        echo "  $label {$name}[{$delta}]: " . implode('; ', $notes) . "\n";
        $item->value = $new;
        $changed = TRUE;
      }
    }
  }
  return $changed;
};

$saved = 0;
$touched_nodes = [];
foreach ($node_ids as $nid) {
  $default = $node_storage->load($nid);
  if (!$default) {
    continue;
  }
  $revision_ids = array_unique([$default->getRevisionId(), $node_storage->getLatestRevisionId($nid)]);
  $node_changed = FALSE;
  $paragraphs = [];
  foreach ($revision_ids as $vid) {
    $revision = $vid == $default->getRevisionId() ? $default : $node_storage->loadRevision($vid);
    $label = sprintf('node %d revision %d%s', $nid, $vid, count($revision_ids) > 1 && $vid != $default->getRevisionId() ? ' (draft)' : '');
    if ($fix_entity($revision, $label)) {
      $node_changed = TRUE;
      if ($apply) {
        $revision->setNewRevision(FALSE);
        $revision->setSyncing(TRUE);
        $revision->save();
        $saved++;
      }
    }
    $collect($revision, $paragraphs);
  }
  foreach ($paragraphs as $rid => $paragraph) {
    if ($fix_entity($paragraph, sprintf('node %d paragraph %d (revision %d)', $nid, $paragraph->id(), $rid))) {
      $node_changed = TRUE;
      if ($apply) {
        $paragraph->setNewRevision(FALSE);
        $paragraph->setSyncing(TRUE);
        $paragraph->save();
        $saved++;
      }
    }
  }
  if ($node_changed) {
    $touched_nodes[] = $nid;
  }
}

echo "\nNodes with grids moved to md: " . (implode(', ', $touched_nodes) ?: 'none') . "\n";
echo $apply ? "Saved $saved entity revisions.\n" : "Dry run – nothing saved. Add -- apply to save.\n";
if ($apply && $touched_nodes) {
  \Drupal\Core\Cache\Cache::invalidateTags(array_map(fn ($nid) => "node:$nid", $touched_nodes));
}
