<?php
// Old profile scripts: finds hotspot user profiles still running an older Mikhmon on-login or expiry
// script (see lib/profile_upgrade.php) and offers to update them all at once. The dashboard opens the
// popup by itself, at most once per browser for the same list; the User Profiles page shows a bar
// that opens it. Needs $API and $session; set $profileUpgradeAuto = true to open the popup by itself.
require_once dirname(__DIR__) . '/lib/profile_upgrade.php';

$profileUpgradeAuto = !empty($profileUpgradeAuto);
$profileUpgradeText = function ($name, $fallback, $count = null) {
  $text = isset($GLOBALS[$name]) ? (string) $GLOBALS[$name] : $fallback;
  if ($count !== null) {
    $text = str_replace('{n}', (string) (int) $count, $text);
  }
  return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
};
$profileUpgradeCacheKey = $session . 'profileUpgradeCheckedAt';

if (isset($_POST['profile_upgrade'])) {
  $profileUpgradeIds = array();
  foreach ((array) (isset($_POST['profile_upgrade_ids']) ? $_POST['profile_upgrade_ids'] : array()) as $profileUpgradeId) {
    if (is_string($profileUpgradeId) && preg_match('/^\*[0-9A-Fa-f]+$/', $profileUpgradeId) === 1) {
      $profileUpgradeIds[] = $profileUpgradeId;
    }
  }
  $profileUpgradeUpdated = $profileUpgradeIds ? mikhmon_v3_profile_upgrade_apply($API, $profileUpgradeIds) : array();
  unset($_SESSION[$profileUpgradeCacheKey]);
  $profileUpgradeQuery = $_GET;
  $profileUpgradeQuery['profile-upgraded'] = count($profileUpgradeUpdated);
  echo '<script>window.location=' . json_encode('./?' . http_build_query($profileUpgradeQuery)) . '</script>';
  return;
}

// The dashboard checks a router at most every 30 minutes; the User Profiles page always checks.
if ($profileUpgradeAuto && isset($_SESSION[$profileUpgradeCacheKey]) && time() - (int) $_SESSION[$profileUpgradeCacheKey] < 1800) {
  return;
}
$profileUpgradeList = mikhmon_v3_profile_upgrade_outdated(mikhmon_v3_profile_upgrade_scan($API));
$profileUpgradeFixable = array_values(array_filter($profileUpgradeList, function ($check) {
  return $check['status'] === 'outdated';
}));
if (empty($profileUpgradeFixable)) {
  $_SESSION[$profileUpgradeCacheKey] = time();
}
$profileUpgradeDone = isset($_GET['profile-upgraded']) ? (int) $_GET['profile-upgraded'] : -1;

if ($profileUpgradeDone > 0) { ?>
<div class="profile-upgrade-done" data-testid="profile-upgrade-done" role="status"><i class="fa fa-check"></i> <?= $profileUpgradeText('_profile_upgrade_done', 'Profiles updated: {n}.', $profileUpgradeDone) ?></div>
<?php }
if (empty($profileUpgradeList)) {
  return;
}
$profileUpgradeSignature = substr(sha1($session . '|' . implode('|', array_column($profileUpgradeList, 'name'))), 0, 16);
?>
<style>
  .profile-upgrade-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin: 0 0 12px; padding: 10px 14px; border-radius: 4px; border: 1px solid rgba(245, 165, 36, .55); background: rgba(245, 165, 36, .12); font-size: 13px; }
  .profile-upgrade-bar .fa-exclamation-triangle { color: #f5a524; }
  .profile-upgrade-bar .btn { margin-left: auto; }
  .profile-upgrade-done { margin: 0 0 12px; padding: 10px 14px; border-radius: 4px; border: 1px solid rgba(52, 211, 153, .55); background: rgba(52, 211, 153, .12); font-size: 13px; }
  .profile-upgrade-done .fa-check { color: #34d399; }
  .profile-upgrade-modal { position: fixed; inset: 0; z-index: 1050; display: flex; align-items: flex-start; justify-content: center; padding: 6vh 16px 16px; background: rgba(0, 0, 0, .55); animation: profile-upgrade-fade 160ms ease-out; overflow-y: auto; }
  .profile-upgrade-modal[hidden] { display: none; }
  .profile-upgrade-dialog { width: 100%; max-width: 540px; margin: 0; box-shadow: 0 12px 40px rgba(0, 0, 0, .45); animation: profile-upgrade-pop 180ms ease-out; }
  .profile-upgrade-dialog .card-header { display: flex; align-items: center; justify-content: space-between; }
  .profile-upgrade-close { opacity: .7; padding: 2px 6px; }
  .profile-upgrade-close:hover { opacity: 1; }
  .profile-upgrade-intro { font-size: 13px; line-height: 1.5; margin: 0 0 12px; }
  .profile-upgrade-list { margin: 0 0 12px; padding: 0; list-style: none; border: 1px solid rgba(128, 128, 128, .25); border-radius: 4px; max-height: 40vh; overflow-y: auto; }
  .profile-upgrade-list li { display: flex; align-items: center; gap: 8px; padding: 7px 10px; font-size: 13px; }
  .profile-upgrade-list li + li { border-top: 1px solid rgba(128, 128, 128, .18); }
  .profile-upgrade-list label { display: flex; align-items: center; justify-content: flex-start; gap: 10px; margin: 0; flex: 1; min-width: 0; cursor: pointer; text-align: left; }
  .profile-upgrade-list input[type="checkbox"] { flex: none; width: 15px; height: 15px; margin: 0; }
  .profile-upgrade-name { flex: 1; min-width: 0; text-align: left; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .profile-upgrade-tag { margin-left: auto; font-size: 11px; opacity: .65; white-space: nowrap; }
  .profile-upgrade-manual { font-size: 12px; line-height: 1.45; opacity: .85; margin: 0 0 6px; }
  .profile-upgrade-manual a { color: #20a8d8; }
  .profile-upgrade-footer { display: flex; justify-content: flex-end; gap: 8px; padding-top: 4px; }
  @keyframes profile-upgrade-fade { from { opacity: 0; } to { opacity: 1; } }
  @keyframes profile-upgrade-pop { from { opacity: 0; transform: translateY(-8px) scale(.98); } to { opacity: 1; transform: none; } }
  @media (prefers-reduced-motion: reduce) { .profile-upgrade-modal, .profile-upgrade-dialog { animation: none !important; } }
</style>
<?php if (!$profileUpgradeAuto) { ?>
<div class="profile-upgrade-bar" data-testid="profile-upgrade-bar">
  <i class="fa fa-exclamation-triangle"></i>
  <span><?= $profileUpgradeText('_profile_upgrade_bar', 'Some profiles use an old Mikhmon script ({n}).', count($profileUpgradeList)) ?></span>
  <span data-activate-on-mousedown class="btn bg-warning pointer" id="profile-upgrade-open" role="button" tabindex="0" aria-haspopup="dialog" aria-controls="profile-upgrade-modal"><?= $profileUpgradeText('_profile_upgrade_review', 'Review') ?></span>
</div>
<?php } ?>
<div class="profile-upgrade-modal" id="profile-upgrade-modal" role="dialog" aria-modal="true" aria-labelledby="profile-upgrade-title" data-testid="profile-upgrade-modal"
  data-auto="<?= $profileUpgradeAuto ? '1' : '0' ?>" data-signature="<?= $profileUpgradeSignature ?>" hidden>
  <form class="card profile-upgrade-dialog" method="post" action="">
    <div class="card-header">
      <h3 class="card-title" id="profile-upgrade-title"><i class="fa fa-wrench"></i> <?= $profileUpgradeText('_profile_upgrade_title', 'Update old profile scripts') ?></h3>
      <span data-activate-on-mousedown class="profile-upgrade-close pointer" data-profile-upgrade-close role="button" tabindex="0" aria-label="<?= $profileUpgradeText('_profile_upgrade_later', 'Later') ?>"><i class="fa fa-close"></i></span>
    </div>
    <div class="card-body">
      <input type="hidden" name="profile_upgrade" value="1">
      <?php if ($profileUpgradeFixable) { ?>
      <p class="profile-upgrade-intro"><?= $profileUpgradeText('_profile_upgrade_intro', 'These profiles still use an old Mikhmon script that reads the RouterOS 7 date wrong. Their sales are saved under the wrong month, so the Report shows 0, and vouchers may not expire on time. Updating keeps each profile\'s price, validity and lock; only the script changes.') ?></p>
      <ul class="profile-upgrade-list">
        <?php foreach ($profileUpgradeFixable as $check) { ?>
        <li><label>
          <input type="checkbox" name="profile_upgrade_ids[]" value="<?= htmlspecialchars($check['id'], ENT_QUOTES, 'UTF-8') ?>" checked>
          <span class="profile-upgrade-name"><?= htmlspecialchars($check['name'], ENT_QUOTES, 'UTF-8') ?></span>
          <span class="profile-upgrade-tag"><?= $check['on_login_changed'] ? $profileUpgradeText('_profile_upgrade_tag_script', 'Old script') : $profileUpgradeText('_profile_upgrade_tag_monitor', 'Expiry check missing or old') ?></span>
        </label></li>
        <?php } ?>
      </ul>
      <?php } ?>
      <?php $profileUpgradeManual = array_values(array_filter($profileUpgradeList, function ($check) { return $check['status'] === 'manual'; }));
      if ($profileUpgradeManual) { ?>
      <p class="profile-upgrade-manual"><?= $profileUpgradeText('_profile_upgrade_manual', 'Not changed here because they have extra commands or settings Mikhmon can\'t read. Open each one, check it and save it:') ?>
        <?php foreach ($profileUpgradeManual as $index => $check) { ?><?= $index > 0 ? ', ' : ' ' ?><a href="./?user-profile=<?= rawurlencode($check['id']) ?>&amp;session=<?= rawurlencode($session) ?>"><?= htmlspecialchars($check['name'], ENT_QUOTES, 'UTF-8') ?></a><?php } ?>
      </p>
      <?php } ?>
      <div class="profile-upgrade-footer">
        <span data-activate-on-mousedown class="btn bg-secondary pointer" data-profile-upgrade-close role="button" tabindex="0"><?= $profileUpgradeText('_profile_upgrade_later', 'Later') ?></span>
        <?php if ($profileUpgradeFixable) { ?>
        <button type="submit" class="btn bg-primary" id="profile-upgrade-submit" data-label="<?= $profileUpgradeText('_profile_upgrade_submit', 'Update now ({n})') ?>"><i class="fa fa-wrench"></i> <span><?= $profileUpgradeText('_profile_upgrade_submit', 'Update now ({n})', count($profileUpgradeFixable)) ?></span></button>
        <?php } ?>
      </div>
    </div>
  </form>
</div>
<script>
  (function () {
    var modal = document.getElementById('profile-upgrade-modal');
    if (!modal) {
      return;
    }
    var storageKey = 'mikhmon-profile-upgrade-later:' + modal.getAttribute('data-signature');
    var submit = document.getElementById('profile-upgrade-submit');
    var lastFocus = null;

    function activate(element, handler) {
      element.addEventListener('click', handler);
      element.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          handler(event);
        }
      });
    }
    function open() {
      lastFocus = document.activeElement;
      modal.hidden = false;
    }
    function close() {
      modal.hidden = true;
      if (modal.getAttribute('data-auto') === '1') {
        try { localStorage.setItem(storageKey, '1'); } catch (error) {}
      }
      if (lastFocus && lastFocus.focus) {
        lastFocus.focus();
      }
    }

    Array.prototype.forEach.call(modal.querySelectorAll('[data-profile-upgrade-close]'), function (element) {
      activate(element, close);
    });
    modal.addEventListener('click', function (event) {
      if (event.target === modal) {
        close();
      }
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && !modal.hidden) {
        close();
      }
    });
    var opener = document.getElementById('profile-upgrade-open');
    if (opener) {
      activate(opener, open);
    }
    if (submit) {
      modal.addEventListener('change', function () {
        var count = modal.querySelectorAll('input[name="profile_upgrade_ids[]"]:checked').length;
        submit.disabled = count === 0;
        submit.querySelector('span').textContent = submit.getAttribute('data-label').replace('{n}', count);
      });
      modal.querySelector('form').addEventListener('submit', function () {
        submit.disabled = true;
        submit.querySelector('i').className = 'fa fa-circle-o-notch fa-spin';
      });
    }

    var dismissed = false;
    try { dismissed = localStorage.getItem(storageKey) === '1'; } catch (error) {}
    if (modal.getAttribute('data-auto') === '1' && !dismissed && submit) {
      open();
    }
  })();
</script>
