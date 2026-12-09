<?php

/**
 * @file
 * Makes the rhythm tables on node 18640 safe to edit in CKEditor 5.
 *
 * Split words in a rhythm table use one <span> per syllable inside a spanning
 * cell, e.g. <td colspan="2"><span>be</span><span>rry</span></td>, so each
 * syllable sits over its own note. CKEditor 5 merges side-by-side identical
 * spans into one (<span>berry</span>), which breaks that layout the first
 * time the page is saved. Giving each span its own numbered class keeps them
 * apart; the theme CSS doesn't use the classes, so the tables look the same:
 *
 *   <span class="rhythm-table__part rhythm-table__part--1">be</span>
 *   <span class="rhythm-table__part rhythm-table__part--2">rry</span>
 *
 * Fixes the paragraph revisions used by both the published revision and the
 * latest (draft) revision of each node. Paragraphs are saved in place, without
 * a new revision, because the change doesn't alter what the page shows.
 *
 * Usage (dry run first, then apply):
 *   ddev drush php:script private/scripts/rhythm_table_split_syllable_classes.php
 *   ddev drush php:script private/scripts/rhythm_table_split_syllable_classes.php -- apply
 */

use Drupal\Core\Entity\FieldableEntityInterface;

$apply = in_array('apply', $extra ?? [], TRUE);
$node_ids = [18640];

$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$paragraph_storage = \Drupal::entityTypeManager()->getStorage('paragraph');

/**
 * Numbers the spans in rhythm table cells that hold more than one.
 */
$number_spans = function (string $html, int &$cells, array &$skipped): string {
  return preg_replace_callback('#<table\b[^>]*\bclass="[^"]*\brhythm-table\b[^"]*"[^>]*>.*?</table>#is', function ($t) use (&$cells, &$skipped) {
    return preg_replace_callback('#(<td\b[^>]*>)(.*?)(</td>)#is', function ($m) use (&$cells, &$skipped) {
      if (preg_match_all('#<span\b([^>]*)>#i', $m[2], $spans) < 2) {
        return $m[0];
      }
      // Only plain <span> tags are expected; leave anything else alone.
      if (array_filter($spans[1], fn ($attrs) => trim($attrs) !== '')) {
        $skipped[] = trim(strip_tags($m[2]));
        return $m[0];
      }
      $cells++;
      $i = 0;
      $inner = preg_replace_callback('#<span>#i', function () use (&$i) {
        $i++;
        return '<span class="rhythm-table__part rhythm-table__part--' . $i . '">';
      }, $m[2]);
      return $m[1] . $inner . $m[3];
    }, $t[0]);
  }, $html);
};

/**
 * Collects paragraph revision IDs referenced by an entity, recursively.
 */
$collect = function (FieldableEntityInterface $entity, array &$ids) use (&$collect, $paragraph_storage): void {
  foreach ($entity->getFields() as $field) {
    if ($field->getFieldDefinition()->getType() !== 'entity_reference_revisions') {
      continue;
    }
    foreach ($field as $item) {
      $rid = $item->target_revision_id;
      if ($rid && !isset($ids[$rid]) && ($p = $paragraph_storage->loadRevision($rid))) {
        $ids[$rid] = TRUE;
        $collect($p, $ids);
      }
    }
  }
};

$total_cells = $saved = 0;
$skipped = [];
foreach ($node_ids as $nid) {
  $revision_ids = array_unique([
    $node_storage->load($nid)->getRevisionId(),
    $node_storage->getLatestRevisionId($nid),
  ]);
  $paragraph_rids = [];
  foreach ($revision_ids as $vid) {
    $collect($node_storage->loadRevision($vid), $paragraph_rids);
  }
  echo "Node $nid: revisions " . implode(', ', $revision_ids) . ', ' . count($paragraph_rids) . " paragraph revisions\n";

  foreach (array_keys($paragraph_rids) as $rid) {
    $paragraph = $paragraph_storage->loadRevision($rid);
    $changed = FALSE;
    foreach ($paragraph->getFields() as $name => $field) {
      if (!in_array($field->getFieldDefinition()->getType(), ['text', 'text_long', 'text_with_summary'], TRUE)) {
        continue;
      }
      foreach ($field as $delta => $item) {
        if ($item->format !== 'full_html' || $item->value === NULL) {
          continue;
        }
        $cells = 0;
        $new = $number_spans($item->value, $cells, $skipped);
        if ($new === $item->value) {
          continue;
        }
        echo sprintf("  paragraph %d (revision %d) %s[%d]: %d split cells\n", $paragraph->id(), $rid, $name, $delta, $cells);
        $total_cells += $cells;
        $item->value = $new;
        $changed = TRUE;
      }
    }
    if ($changed && $apply) {
      $paragraph->setNewRevision(FALSE);
      $paragraph->setSyncing(TRUE);
      $paragraph->save();
      $saved++;
    }
  }
}

echo "\nSplit cells numbered: $total_cells\n";
if ($skipped) {
  echo "Skipped (spans already have attributes): " . implode(' | ', $skipped) . "\n";
}
echo $apply ? "Saved $saved paragraph revisions.\n" : "Dry run – nothing saved. Add -- apply to save.\n";
if ($apply) {
  \Drupal\Core\Cache\Cache::invalidateTags(array_map(fn ($nid) => "node:$nid", $node_ids));
}
