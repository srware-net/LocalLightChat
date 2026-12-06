<?php
declare(strict_types=1);

// The Images API now exposes typed modality descriptors as well as legacy
// architecture and flat supported_parameters metadata.
function llc_or_image_modalities(array $model, string $direction): array {
  $field = $direction . '_modalities';
  foreach ([$model[$field] ?? null, $model['architecture'][$field] ?? null, $model['supported_' . $field] ?? null] as $entries) {
    if (!is_array($entries)) continue;
    $types = [];
    foreach ($entries as $entry) {
      $type = is_array($entry) ? ($entry['type'] ?? null) : $entry;
      if (is_string($type) && trim($type) !== '') $types[] = strtolower(trim($type));
    }
    if ($types) return array_values(array_unique($types));
  }
  return [];
}

function llc_or_image_catalog_model(array $model): ?array {
  $id = is_string($model['id'] ?? null) ? trim($model['id']) : '';
  if ($id === '') return null;
  $outs = llc_or_image_modalities($model, 'output');
  $ins = llc_or_image_modalities($model, 'input');
  if ($outs && !in_array('image', $outs, true)) return null;

  // Keep the legacy parameter superset, and fill missing parameters from the
  // image-specific descriptor. Do not lose legacy-only constraints.
  $params = is_array($model['supported_parameters'] ?? null) ? $model['supported_parameters'] : [];
  foreach ((array)($model['output_modalities'] ?? []) as $entry) {
    if (is_array($entry) && ($entry['type'] ?? null) === 'image' && is_array($entry['supported_parameters'] ?? null)) {
      $params += $entry['supported_parameters'];
    }
  }
  $refs = is_array($params['input_references'] ?? null) ? $params['input_references'] : null;
  foreach ((array)($model['input_modalities'] ?? []) as $entry) {
    if (!is_array($entry) || ($entry['type'] ?? null) !== 'image') continue;
    $nested = $entry['supported_inputs']['references'] ?? null;
    if (is_array($nested)) {
      $refs = ($refs ?? []) + $nested;
      break;
    }
  }
  if ($refs !== null) $params['input_references'] = $refs;
  $minRefs = max(0, (int)($refs['min'] ?? 0));
  // Unknown maximum is not zero: the API documents image input as reference
  // support, even if a provider has not published a numeric limit.
  $imageInput = in_array('image', $ins, true);
  $maxRefs = isset($refs['max']) ? max(0, (int)$refs['max']) : ($imageInput || $refs !== null ? null : 0);
  $textInput = !$ins || in_array('text', $ins, true);
  $generation = $textInput && $minRefs === 0;
  $editing = ($imageInput || ($refs !== null && !$ins) || ($refs !== null && ($maxRefs ?? 0) > 0))
    && $minRefs <= 4 && ($maxRefs === null || $maxRefs >= max(1, $minRefs));

  // The attachment pipeline only accepts raster images, not SVG.
  $formats = $params['output_format']['values'] ?? [];
  if (is_array($formats) && $formats) {
    $formats = array_map('strtolower', array_filter($formats, 'is_string'));
    if (!array_intersect(['png', 'jpeg', 'jpg', 'webp', 'gif'], $formats)) return null;
  }
  if (!$generation && !$editing) return null;
  $name = is_string($model['name'] ?? null) ? trim($model['name']) : '';
  return [
    'id' => $id,
    'name' => $name !== '' ? $name : $id,
    'context_length' => $model['context_length'] ?? null,
    'output_modalities' => $outs,
    'input_modalities' => $ins,
    'pricing' => is_array($model['pricing'] ?? null) ? $model['pricing'] : [],
    'supports_generation' => $generation,
    'supports_editing' => $editing,
    'min_input_references' => $minRefs,
    'max_input_references' => $maxRefs,
    'supported_parameters' => $params,
  ];
}

function llc_or_image_parse_catalog(array $response): array {
  if (!is_array($response['data'] ?? null) || !array_is_list($response['data'])) {
    throw new RuntimeException('Unexpected OpenRouter image model catalog response (missing data list).');
  }
  $models = [];
  foreach ($response['data'] as $entry) {
    if (is_array($entry) && ($model = llc_or_image_catalog_model($entry)) !== null) $models[] = $model;
  }
  usort($models, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
  return $models;
}
