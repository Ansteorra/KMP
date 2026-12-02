<?php

/**
 * Persistent notice shown on every page of a training tenant.
 *
 * @var \App\View\AppView $this
 * @var bool|null $trainingEnvironment Whether the current tenant is a training tenant
 */

if (empty($trainingEnvironment)) {
    return;
}
?>
<div class="alert alert-warning d-flex flex-wrap align-items-baseline gap-2 mb-3 kmp-training-banner"
    role="note" aria-labelledby="kmp-training-banner-title">
    <strong id="kmp-training-banner-title"><?= __('Training environment') ?></strong>
    <span><?= __(
        'Practice freely: these people and records are not real, email goes only to a practice '
        . 'mailbox, and everything is reset regularly.',
    ) ?></span>
</div>
