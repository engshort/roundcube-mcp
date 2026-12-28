<?php defined('RCUBE_INSTALL_PATH') or exit; ?>
<div class="formcontent mcp-consent">
  <section class="mcp-sheet" aria-labelledby="mcp-title">
    <div class="mcp-brand">
      <?php if ($logo): ?><img src="<?= html::quote($app->output->asset_url($logo)) ?>" alt="" width="32" height="32"><?php endif ?>
      <?= html::quote($brand) ?>
    </div>
    <h2 id="mcp-title"><?= $t($row || $enterCode ? 'authorize' : 'module') ?></h2>
    <?php if (!$row): ?>
      <p><?= html::quote($message) ?></p>
      <?php if ($enterCode): ?>
        <form class="mcp-code" method="get" action="<?= html::quote($app->url(['_task' => 'settings'])) ?>">
          <input type="hidden" name="_task" value="settings">
          <input type="hidden" name="_action" value="plugin.mcpcube-pair">
          <label for="mcp-code"><?= $t('code') ?></label>
          <input id="mcp-code" class="form-control" name="user_code" placeholder="XXXX-XXXX" autocapitalize="characters" required>
          <button type="submit" class="btn btn-primary"><?= $t('continue') ?></button>
        </form>
      <?php else: ?>
        <a href="<?= html::quote($app->url(['_task' => 'settings', '_action' => 'plugin.mcpcube-agents'])) ?>"><?= $t('connectionslink') ?></a>
      <?php endif ?>
    <?php else: ?>
      <dl class="mcp-parties">
        <div><dt><?= $t('agent') ?></dt><dd><bdi><?= html::quote($row['client_label']) ?></bdi></dd></div>
        <div><dt><?= $t('mailbox') ?></dt><dd><bdi><?= html::quote($app->user->get_username()) ?></bdi></dd></div>
      </dl>
      <h3><?= $t('scopes') ?><?php if ($readOnly): ?><span class="mcp-read"><?= $t('readonly') ?></span><?php endif ?></h3>
      <?php if (!$readOnly): ?><div class="mcp-caution"><?= $t('chatwarning') ?></div><?php endif ?>
      <ul class="mcp-permissions">
        <?php foreach ($scopes as $scope): ?>
          <li><label>
            <input form="mcp-grant" type="checkbox" name="_scopes[]" value="<?= html::quote($scope) ?>" <?= $scope === 'mail.read' ? 'checked disabled' : '' ?>>
            <?= $t($scope) ?></label>
          </li>
        <?php endforeach ?>
      </ul>
      <form id="mcp-grant" method="post" action="<?= html::quote($app->url(['_task' => 'settings', '_action' => 'plugin.mcpcube-pair'])) ?>">
        <input type="hidden" name="_token" value="<?= html::quote($app->get_request_token()) ?>">
        <input type="hidden" name="_user_code" value="<?= html::quote($row['user_code']) ?>">
        <?php $duration = array_key_first($terms); ?>
        <input type="hidden" name="_grant_seconds" value="<?= (int) $duration ?>">
        <p><strong><?= $t($duration === 90 * 86400 ? 'days90' : 'duration') ?></strong>
          <?= html::quote(sprintf(self::text('enddate'), $app->format_date(
              gmdate('Y-m-d H:i:s', $terms[$duration]) . ' UTC', 'Y-m-d H:i T'))) ?>
        </p>
        <?php if ($duration === 90 * 86400): ?>
          <p><?= $t('credentialnotice') ?></p>
        <?php endif ?>
        <p class="mcp-advice"><?= $t('warning') ?></p>
        <div class="mcp-decisions">
          <button type="submit" name="_decision" value="deny" class="btn btn-outline-secondary"><?= $t('deny') ?></button>
          <button type="submit" name="_decision" value="approve" class="btn btn-primary"><?= $t('approve') ?></button>
        </div>
        <?php if ($oauth): ?><p class="mcp-return"><?= $t('returnapp') ?></p><?php endif ?>
      </form>
    <?php endif ?>
  </section>
</div>
