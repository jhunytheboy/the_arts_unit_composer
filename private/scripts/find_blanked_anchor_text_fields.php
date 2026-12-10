<?php

/**
 * @file
 * Finds formatted text fields that were blanked by a CKEditor 4 save.
 *
 * anchor_link 3.0.8 (deployed early December 2026) didn't load CKEditor 4's
 * fakeobjects plugin, so any text containing an empty named anchor
 * (<a name="x"></a>) opened in the editor as an empty field. Saving the page
 * then stored the field empty. This lists every node and paragraph revision
 * where a text value that contained such an anchor became empty (or was
 * removed) in the next revision, so the content can be restored from the
 * earlier revision.
 *
 * Read-only: it changes nothing.
 *
 * Usage:
 *   ddev drush php:script private/scripts/find_blanked_anchor_text_fields.php
 */

$db = \Drupal::database();
$efm = \Drupal::service('entity_field.manager');
$etm = \Drupal::entityTypeManager();

// An anchor with a name and no content between the tags.
$empty_anchor = '/<a\b[^>]*\bname="[^"]*"[^>]*>\s*<\/a>/i';

$found = 0;
foreach (['node', 'paragraph'] as $entity_type_id) {
  $entity_type = $etm->getDefinition($entity_type_id);
  $revision_table = $entity_type->getRevisionTable();
  $id_key = $entity_type->getKey('id');
  $revision_key = $entity_type->getKey('revision');

  foreach ($efm->getFieldStorageDefinitions($entity_type_id) as $name => $storage) {
    if (!in_array($storage->getType(), ['text', 'text_long', 'text_with_summary'], TRUE) || $storage->isBaseField()) {
      continue;
    }
    $table = $entity_type_id . '_revision__' . $name;
    if (!$db->schema()->tableExists($table)) {
      continue;
    }

    // Every revision of every entity that ever had an empty anchor in this
    // field, with the field value (NULL when the revision has no value).
    $ids = $db->query("SELECT DISTINCT entity_id FROM {{$table}} WHERE {$name}_value LIKE :a", [':a' => '%name="%'])->fetchCol();
    foreach (array_chunk($ids, 500) as $chunk) {
      $rows = $db->query(
        "SELECT r.{$id_key} AS id, r.{$revision_key} AS rid, f.{$name}_value AS v
         FROM {{$revision_table}} r
         LEFT JOIN {{$table}} f ON f.revision_id = r.{$revision_key} AND f.delta = 0
         WHERE r.{$id_key} IN (:ids[])
         ORDER BY r.{$id_key}, r.{$revision_key}",
        [':ids[]' => $chunk]
      )->fetchAll();

      $prev = NULL;
      foreach ($rows as $row) {
        if ($prev && $prev->id === $row->id
          && $prev->v !== NULL && preg_match($empty_anchor, $prev->v)
          && trim(strip_tags((string) $row->v)) === '') {
          $found++;
          $where = "$entity_type_id $row->id";
          $when = '';
          if ($entity_type_id === 'node') {
            $when = date('Y-m-d H:i', (int) $db->query('SELECT revision_timestamp FROM {node_revision} WHERE vid = :v', [':v' => $row->rid])->fetchField());
          }
          else {
            $parent = $db->query('SELECT parent_type, parent_id FROM {paragraphs_item_field_data} WHERE id = :id', [':id' => $row->id])->fetchAssoc();
            $where .= $parent ? " (in {$parent['parent_type']} {$parent['parent_id']})" : '';
          }
          echo sprintf("%s, field %s: revision %s had %d characters, revision %s is empty%s\n",
            $where, $name, $prev->rid, strlen($prev->v), $row->rid, $when ? " (saved $when)" : '');
        }
        $prev = $row;
      }
    }
  }
}

echo $found ? "\n$found blanked value(s) found.\n" : "No blanked values found.\n";
