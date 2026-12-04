<?php

use Cake\Utility\Inflector;

/**
 * Dataverse Table Row Actions Element
 *
 * Renders action buttons for a table row based on configuration and user permissions.
 * Supports modal buttons, post links, and regular links with conditions and data attributes.
 *
 * @var \App\View\AppView $this
 * @var array $actions Action configurations from GridColumns::getRowActions()
 * @var object|array $row The current row data
 * @var \Authorization\Identity|null $user Current user for permission checks
 */

$user = $user ?? null;

/**
 * Get a nested value from an array/object using dot notation
 */
$getNestedValue = function ($path, $data) {
    $parts = explode('.', $path);
    $value = $data;
    foreach ($parts as $part) {
        if (is_array($value) && isset($value[$part])) {
            $value = $value[$part];
        } elseif (is_object($value) && isset($value->{$part})) {
            $value = $value->{$part};
        } else {
            return null;
        }
    }

    return $value;
};

/**
 * Process template strings like {{member.sca_name}}
 */
$processTemplate = function ($template, $data) use ($getNestedValue) {
    return preg_replace_callback('/\{\{([^}]+)\}\}/', function ($matches) use ($data, $getNestedValue) {
        return (string)($getNestedValue($matches[1], $data) ?? '');
    }, $template);
};

/**
 * Append additional URL path arguments from static values or row fields.
 */
$appendExtraArgs = function (array &$urlParams, array $extraArgs, $data) use ($getNestedValue): void {
    foreach ($extraArgs as $extraArg) {
        if (is_array($extraArg) && isset($extraArg['field'])) {
            $urlParams[] = $getNestedValue($extraArg['field'], $data);
            continue;
        }

        $urlParams[] = $extraArg;
    }
};

foreach ($actions as $action) :
    // Check status filter (only show action for certain statuses)
    if (!empty($action['statusFilter'])) {
        $rowStatus = $getNestedValue('status', $row);
        if (!in_array($rowStatus, $action['statusFilter'])) {
            continue;
        }
    }

    // Check conditions
    if (!empty($action['condition'])) {
        $skip = false;
        foreach ($action['condition'] as $field => $expectedValue) {
            $actualValue = $getNestedValue($field, $row);
            // Handle boolean comparisons
            if (is_bool($expectedValue)) {
                if ((bool)$actualValue !== $expectedValue) {
                    $skip = true;
                    break;
                }
            } else {
                if ($actualValue != $expectedValue) {
                    $skip = true;
                    break;
                }
            }
        }
        if ($skip) {
            continue;
        }
    }

    // Check permission
    if (!empty($action['permission']) && $user) {
        if (!$user->checkCan($action['permission'], $row)) {
            continue;
        }
    }

    // Build button label
    $label = '';
    if (!empty($action['icon'])) {
        $label .= $this->Icon->render($action['icon']);
        if (!empty($action['label'])) {
            $label .= ' ';
        }
    }
    if (!empty($action['label'])) {
        $label .= h(__($action['label']));
    }

    // Build button class
    $buttonClass = $action['class'] ?? 'btn btn-sm btn-secondary';
    $title = !empty($action['title']) ? $processTemplate($action['title'], $row) : null;
    $ariaLabel = !empty($action['ariaLabel']) ? $processTemplate($action['ariaLabel'], $row) : $title;
    if (($ariaLabel === null || $ariaLabel === '') && empty($action['label'])) {
        $actionName = $action['key'] ?? $action['url']['action'] ?? $action['icon'] ?? 'action';
        $ariaLabel = __(Inflector::humanize(Inflector::underscore($actionName)));
    }

    // Render based on action type
    switch ($action['type']) :
        case 'modal':
            // Build data attributes for modal buttons
            $dataAttrs = [];
            $dataAttrs['data-bs-toggle'] = 'modal';
            $dataAttrs['data-bs-target'] = $action['modalTarget'];

            if (!empty($action['dataAttributes'])) {
                foreach ($action['dataAttributes'] as $attrKey => $attrValue) {
                    if (is_array($attrValue)) {
                        if (array_key_exists('_rowField', $attrValue)) {
                            $dataAttrs['data-' . $attrKey] = $getNestedValue($attrValue['_rowField'], $row);
                            continue;
                        }

                        // Build JSON object with row data
                        $jsonData = [];
                        foreach ($attrValue as $jsonKey => $fieldPath) {
                            $jsonData[$jsonKey] = $getNestedValue($fieldPath, $row);
                        }
                        // Store as JSON for manual rendering
                        $dataAttrs['data-' . $attrKey] = $jsonData;
                    } else {
                        $dataAttrs['data-' . $attrKey] = $processTemplate($attrValue, $row);
                    }
                }
            }

            // Build button HTML manually to properly escape JSON in attributes
            $attrParts = [];
            $attrParts[] = 'type="button"';
            $attrParts[] = 'class="' . h($buttonClass) . '"';
            if ($title !== null && $title !== '') {
                $attrParts[] = 'title="' . h($title) . '"';
            }
            if ($ariaLabel !== null && $ariaLabel !== '') {
                $attrParts[] = 'aria-label="' . h($ariaLabel) . '"';
            }
            foreach ($dataAttrs as $attrName => $attrValue) {
                if (is_array($attrValue)) {
                    // JSON encode and HTML escape for attribute
                    $jsonStr = json_encode($attrValue);
                    $attrParts[] = $attrName . "='" . h($jsonStr) . "'";
                } else {
                    $attrParts[] = $attrName . '="' . h($attrValue) . '"';
                }
            }
            echo '<button ' . implode(' ', $attrParts) . '>' . $label . '</button> ';
            break;

        case 'postLink':
            // Build URL for post link
            $url = $action['url'];
            $urlParams = [
                'plugin' => $url['plugin'] ?? null,
                'controller' => $url['controller'],
                'action' => $url['action'],
            ];

            // Add the ID from the row
            if (!empty($url['idField'])) {
                $urlParams[] = $getNestedValue($url['idField'], $row);
            }
            if (!empty($url['extraArgs']) && is_array($url['extraArgs'])) {
                $appendExtraArgs($urlParams, $url['extraArgs'], $row);
            }

            // Build confirm message
            $confirmMessage = null;
            if (!empty($action['confirmMessage'])) {
                $confirmMessage = $processTemplate($action['confirmMessage'], $row);
            }

            $postLinkOptions = [
                'escapeTitle' => false,
                'class' => $buttonClass,
                'confirm' => $confirmMessage,
            ];
            if ($title !== null && $title !== '') {
                $postLinkOptions['title'] = $title;
            }
            if ($ariaLabel !== null && $ariaLabel !== '') {
                $postLinkOptions['aria-label'] = $ariaLabel;
            }

            if (!empty($action['turbo'])) {
                $postLinkOptions['data-turbo'] = 'true';
            }

            if (empty($action['turbo'])) {
                // Wrap in data-turbo="false" to prevent Turbo from intercepting
                // the form submission. CakePHP's postLink uses requestSubmit()
                // which fires a submit event Turbo would otherwise capture,
                // causing a TurboFrameMissingError when the redirect response
                // doesn't contain the expected turbo-frame.
                echo '<div data-turbo="false" style="display:contents;">';
            }

            echo $this->Form->postLink($label, $urlParams, $postLinkOptions);

            if (empty($action['turbo'])) {
                echo '</div> ';
            } else {
                echo ' ';
            }
            break;

        case 'link':
            // Build URL for regular link
            $url = $action['url'];
            $urlParams = [
                'plugin' => $url['plugin'] ?? null,
                'controller' => $url['controller'],
                'action' => $url['action'],
            ];

            // Add the ID from the row
            if (!empty($url['idField'])) {
                $urlParams[] = $getNestedValue($url['idField'], $row);
            }
            if (!empty($url['extraArgs']) && is_array($url['extraArgs'])) {
                $appendExtraArgs($urlParams, $url['extraArgs'], $row);
            }

            $linkOptions = [
                'escapeTitle' => false,
                'class' => $buttonClass,
                'data-turbo-frame' => '_top',
            ];
            if ($title !== null && $title !== '') {
                $linkOptions['title'] = $title;
            }
            if ($ariaLabel !== null && $ariaLabel !== '') {
                $linkOptions['aria-label'] = $ariaLabel;
            }

            echo $this->Html->link($label, $urlParams, $linkOptions);
            echo ' ';
            break;

        case 'button':
            // Generic button with data attributes (no modal, no link)
            $dataAttrs = [];
            if (!empty($action['dataAttributes'])) {
                foreach ($action['dataAttributes'] as $attrKey => $attrValue) {
                    if (is_array($attrValue)) {
                        $jsonData = [];
                        foreach ($attrValue as $jsonKey => $fieldPath) {
                            $jsonData[$jsonKey] = $getNestedValue($fieldPath, $row);
                        }
                        $dataAttrs['data-' . $attrKey] = $jsonData;
                    } else {
                        $dataAttrs['data-' . $attrKey] = $processTemplate($attrValue, $row);
                    }
                }
            }

            $attrParts = [];
            $attrParts[] = 'type="button"';
            $attrParts[] = 'class="' . h($buttonClass) . '"';
            if ($title !== null && $title !== '') {
                $attrParts[] = 'title="' . h($title) . '"';
            }
            if ($ariaLabel !== null && $ariaLabel !== '') {
                $attrParts[] = 'aria-label="' . h($ariaLabel) . '"';
            }
            foreach ($dataAttrs as $attrName => $attrValue) {
                if (is_array($attrValue)) {
                    $jsonStr = json_encode($attrValue);
                    $attrParts[] = $attrName . "='" . h($jsonStr) . "'";
                } else {
                    $attrParts[] = $attrName . '="' . h($attrValue) . '"';
                }
            }
            echo '<button ' . implode(' ', $attrParts) . '>' . $label . '</button> ';
            break;
    endswitch;
endforeach;
