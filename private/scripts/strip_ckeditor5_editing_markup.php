<?php

/**
 * @file
 * Strips CKEditor 5 editing-only markup from saved text.
 *
 * Text saved through CKEditor 5 between the Stage 1 switch (12 Dec 2026) and
 * the the_arts_unit_utils cleanData plugin (13 Dec 2026) can contain:
 *
 * - data-list-item-id="e…" on every <li> (CKEditor 47 writes a random id on
 *   each list item unless asked not to);
 * - class="… ck-widget" and contenteditable="false" on ckeditor_bs_grid's
 *   grid and row divs.
 *
 * None of it shows on the front end (Basic HTML strips it), but it bloats the
 * stored HTML and revision comparisons. New saves no longer add it.
 *
 * Fixes the published and latest (draft) revisions of each node and the
 * paragraph revisions they use, plus custom blocks, in place (no new
 * revision). Any ck-widget, contenteditable or data-list-item-id still left
 * afterwards is listed for a manual look.
 *
 * Usage (dry run first, then apply):
 *   ddev drush php:script private/scripts/strip_ckeditor5_editing_markup.php
 *   ddev drush php:script private/scripts/strip_ckeditor5_editing_markup.php -- apply
 */

use Drupal\Core\Entity\FieldableEntityInterface;

$apply = in_array('apply', $extra ?? [], TRUE);

/**
 * Cleans one HTML value; counts what it removed in $counts.
 */
$clean = function (string $html, array &$counts): string {
  $html = preg_replace_callback('#<li\b[^>]*>#i', function ($m) use (&$counts) {
    $tag = preg_replace('#\s+data-list-item-id="[^"]*"#i', '', $m[0], -1, $n);
    $counts['list ids'] += $n;
    return $tag;
  }, $html);

  return preg_replace_callback('#<div\b[^>]*>#i', function ($m) use (&$counts) {
    $tag = $m[0];
    if (!preg_match('#\bclass="([^"]*)"#i', $tag, $c) || !preg_match('/(^|\s)(bs_grid|row)(\s|$)/', $c[1])) {
      return $tag;
    }
    $classes = trim(preg_replace('/(^|\s)ck-widget(?=\s|$)/', ' ', $c[1]));
    $classes = preg_replace('/\s+/', ' ', $classes);
    if ($classes !== trim(preg_replace('/\s+/', ' ', $c[1]))) {
      $tag = str_replace($c[0], 'class="' . $classes . '"', $tag);
      $counts['grid ck-widget'] += 1;
    }
    $tag = preg_replace('#\s+contenteditable="false"#i', '', $tag, -1, $n);
    $counts['grid contenteditable'] += $n;
    return $tag;
  }, $html);
};

// Find entities whose saved text has any of the markup.
$db = \Drupal::database();
$targets = ['node' => [], 'block_content' => []];
$columns = $db->query("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME LIKE '%\\_value' AND (TABLE_NAME LIKE 'node\\_revision\\_\\_%' OR TABLE_NAME LIKE 'paragraph\\_revision\\_\\_%' OR TABLE_NAME LIKE 'block\\_content\\_revision\\_\\_%')")->fetchAll();
foreach ($columns as $col) {
  $ids = $db->query("SELECT DISTINCT entity_id FROM {$col->t} WHERE {$col->c} LIKE '%data-list-item-id%' OR {$col->c} LIKE '%ck-widget%' OR {$col->c} LIKE '%contenteditable%'")->fetchCol();
  if (str_starts_with($col->t, 'node_')) {
    $targets['node'] = array_merge($targets['node'], $ids);
    continue;
  }
  if (str_starts_with($col->t, 'block_content_')) {
    $targets['block_content'] = array_merge($targets['block_content'], $ids);
    continue;
  }
  // Walk paragraphs up to their host entity.
  foreach ($ids as $pid) {
    $type = 'paragraph';
    $id = $pid;
    while ($type === 'paragraph' && $id) {
      $parent = $db->query('SELECT parent_type, parent_id FROM {paragraphs_item_field_data} WHERE id = :id LIMIT 1', [':id' => $id])->fetchObject();
      [$type, $id] = $parent ? [$parent->parent_type, $parent->parent_id] : [NULL, NULL];
    }
    if (isset($targets[$type]) && $id) {
      $targets[$type][] = $id;
    }
  }
}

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

$totals = ['list ids' => 0, 'grid ck-widget' => 0, 'grid contenteditable' => 0];
$leftovers = [];

/**
 * Cleans an entity revision's text fields; returns TRUE if anything changed.
 */
$fix_entity = function (FieldableEntityInterface $entity, string $label) use ($clean, &$totals, &$leftovers): bool {
  $changed = FALSE;
  foreach ($entity->getFields() as $name => $field) {
    if (!in_array($field->getFieldDefinition()->getType(), ['text', 'text_long', 'text_with_summary'], TRUE)) {
      continue;
    }
    foreach ($field as $delta => $item) {
      // Only text_with_summary fields have a summary.
      foreach (array_intersect(['value', 'summary'], array_keys($item->getProperties())) as $property) {
        $html = $item->get($property)->getValue();
        if (!is_string($html) || $html === '') {
          continue;
        }
        $counts = ['list ids' => 0, 'grid ck-widget' => 0, 'grid contenteditable' => 0];
        $new = $clean($html, $counts);
        if (preg_match_all('#ck-widget|contenteditable|data-list-item-id#i', $new, $left)) {
          $leftovers[] = "$label {$name}[{$delta}]: " . implode(', ', array_count_values($left[0]));
        }
        if ($new === $html) {
          continue;
        }
        echo "  $label {$name}[{$delta}]" . ($property === 'summary' ? ' summary' : '') . ': ' . implode(', ', array_map(fn ($k, $v) => "$v $k", array_keys(array_filter($counts)), array_filter($counts))) . "\n";
        foreach ($counts as $k => $v) {
          $totals[$k] += $v;
        }
        $item->set($property, $new);
        $changed = TRUE;
      }
    }
  }
  return $changed;
};

$saved = 0;
$touched = [];
foreach ($targets as $entity_type => $ids) {
  $ids = array_unique($ids);
  sort($ids);
  $storage = \Drupal::entityTypeManager()->getStorage($entity_type);
  foreach ($ids as $id) {
    $default = $storage->load($id);
    if (!$default) {
      continue;
    }
    $revision_ids = array_unique([$default->getRevisionId(), $storage->getLatestRevisionId($id)]);
    $entity_changed = FALSE;
    $paragraphs = [];
    foreach ($revision_ids as $vid) {
      $revision = $vid == $default->getRevisionId() ? $default : $storage->loadRevision($vid);
      $label = sprintf('%s %d revision %d%s', $entity_type, $id, $vid, $vid != $default->getRevisionId() ? ' (draft)' : '');
      if ($fix_entity($revision, $label)) {
        $entity_changed = TRUE;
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
      if ($fix_entity($paragraph, sprintf('%s %d paragraph %d (revision %d)', $entity_type, $id, $paragraph->id(), $rid))) {
        $entity_changed = TRUE;
        if ($apply) {
          $paragraph->setNewRevision(FALSE);
          $paragraph->setSyncing(TRUE);
          $paragraph->save();
          $saved++;
        }
      }
    }
    if ($entity_changed) {
      $touched[] = "$entity_type:$id";
    }
  }
}

echo "\nRemoved: " . implode(', ', array_map(fn ($k, $v) => "$v $k", array_keys($totals), $totals)) . "\n";
echo 'Entities: ' . (implode(', ', $touched) ?: 'none') . "\n";
if ($leftovers) {
  echo "Still present after cleaning (check by hand):\n  " . implode("\n  ", array_unique($leftovers)) . "\n";
}
echo $apply ? "Saved $saved entity revisions.\n" : "Dry run – nothing saved. Add -- apply to save.\n";
if ($apply && $touched) {
  // "node:123" / "block_content:4" are also the entities' cache tags.
  \Drupal\Core\Cache\Cache::invalidateTags($touched);
}
