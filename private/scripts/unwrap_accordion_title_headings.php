<?php

/**
 * @file
 * Removes heading tags (<h1>–<h6>) from inside accordion titles (<dt>).
 *
 * A few accordions had their titles typed as headings in CKEditor 4, e.g.
 * <dt><h3>Third-party content attributions</h3></dt>, which shows them at
 * heading size instead of the normal accordion title size. CKEditor 5 drops
 * these headings anyway on the next save; this does it now, so they match
 * every other accordion title. Only the heading tags are removed – the
 * title text and everything else in the <dt> are kept.
 *
 * Checks every formatted text field (text, text_long, text_with_summary) on
 * every entity type. Saves nodes as a new revision with a log message;
 * paragraphs are saved in place.
 *
 * Usage (dry run first, then apply):
 *   ddev drush php:script private/scripts/unwrap_accordion_title_headings.php
 *   ddev drush php:script private/scripts/unwrap_accordion_title_headings.php -- apply
 */

use Drupal\Core\Entity\RevisionLogInterface;

$apply = in_array('apply', $extra ?? [], TRUE);

$etm = \Drupal::entityTypeManager();
$efm = \Drupal::service('entity_field.manager');
$db = \Drupal::database();

/**
 * Unwraps headings inside each <dt>…</dt>. Returns the new value.
 */
$unwrap = function (string $html, array &$titles): string {
  return preg_replace_callback('#<dt\b[^>]*>.*?</dt>#is', function ($m) use (&$titles) {
    if (!preg_match('#<h[1-6]\b#i', $m[0])) {
      return $m[0];
    }
    if (preg_match_all('#<(h[1-6])\b([^>]*)>(.*?)</h[1-6]>#is', $m[0], $hs, PREG_SET_ORDER)) {
      foreach ($hs as $h) {
        $text = trim(html_entity_decode(strip_tags($h[3]), ENT_QUOTES | ENT_HTML5), " \t\n\r\0\x0B\xC2\xA0");
        $titles[] = $h[1] . ($h[2] !== '' && trim($h[2]) !== '' ? ' [' . trim($h[2]) . ']' : '') . ': ' . ($text === '' ? '(empty)' : $text);
      }
    }
    return preg_replace('#</?h[1-6]\b[^>]*>#i', '', $m[0]);
  }, $html);
};

$total = 0;
foreach ($efm->getFieldMap() as $entity_type_id => $fields) {
  $definition = $etm->getDefinition($entity_type_id, FALSE);
  if (!$definition || !$definition->entityClassImplements('Drupal\Core\Entity\FieldableEntityInterface')) {
    continue;
  }
  $storage_definitions = $efm->getFieldStorageDefinitions($entity_type_id);
  $storage = $etm->getStorage($entity_type_id);
  $mapping = method_exists($storage, 'getTableMapping') ? $storage->getTableMapping() : NULL;
  if (!$mapping) {
    continue;
  }
  foreach ($fields as $field_name => $info) {
    if (!in_array($info['type'], ['text', 'text_long', 'text_with_summary'], TRUE)
      || empty($storage_definitions[$field_name])) {
      continue;
    }
    $sd = $storage_definitions[$field_name];
    if (!$mapping->requiresDedicatedTableStorage($sd)) {
      continue;
    }
    $table = $mapping->getDedicatedDataTableName($sd);
    $column = $mapping->getFieldColumnName($sd, 'value');
    $ids = $db->select($table, 't')
      ->fields('t', ['entity_id'])
      ->condition($column, '%<dt%<h%', 'LIKE')
      ->distinct()
      ->execute()
      ->fetchCol();
    foreach ($ids as $id) {
      $entity = $storage->load($id);
      if (!$entity) {
        continue;
      }
      $changed = FALSE;
      $titles = [];
      foreach ($entity->getTranslationLanguages() as $langcode => $language) {
        $translation = $entity->getTranslation($langcode);
        foreach ($translation->get($field_name) as $delta => $item) {
          $new = $unwrap((string) $item->value, $titles);
          if ($new !== $item->value) {
            $item->value = $new;
            $changed = TRUE;
          }
        }
      }
      if (!$changed) {
        continue;
      }
      $total++;
      $label = $entity->label() ?? '';
      echo sprintf("%s %s %s (%s)\n", $apply ? 'FIXED' : 'Would fix', $entity_type_id, $id, $field_name);
      if ($label !== '') {
        echo "  " . $label . "\n";
      }
      foreach ($titles as $title) {
        echo "  - " . $title . "\n";
      }
      if ($apply) {
        if ($entity_type_id === 'node') {
          $entity->setNewRevision(TRUE);
          if ($entity instanceof RevisionLogInterface) {
            $entity->setRevisionLogMessage('Removed heading tags from accordion titles (unwrap_accordion_title_headings.php).');
            $entity->setRevisionUserId(1);
            $entity->setRevisionCreationTime(\Drupal::time()->getRequestTime());
          }
        }
        $entity->save();
      }
    }
  }
}

echo "\n" . ($apply ? "Fixed" : "Would fix") . " $total entities." . ($apply ? '' : " Run with '-- apply' to save.") . "\n";
