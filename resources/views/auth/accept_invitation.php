<?php $__view->extend('layouts.auth'); ?>
<?php $title = 'Accept your invitation'; ?>
<?php $__view->startSection('content'); ?>

<h1 style="font-size:17px;margin:0 0 4px">Accept your invitation</h1>

<?php if (!empty($invalid)): ?>
  <p class="muted small mb-2">That invitation link is not valid. It may have been replaced by a newer one, or already used. Ask whoever invited you to send it again.</p>
<?php elseif (!empty($existing) && empty($signedInAs)): ?>
  <p class="muted small mb-2">This invitation is for an account that already exists (<?= e(\App\Support\Str::maskEmail((string) $email)) ?>). Sign in to that account and you will come straight back here to join.</p>
  <a class="btn btn--primary btn--block" href="/login">Sign in to accept</a>
<?php elseif (!empty($existing)): ?>
  <p class="muted small mb-2">You are signed in as <?= e((string) $email) ?>. Join the team with your existing account.</p>
  <form method="post" action="/invitations/accept">
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <button class="btn btn--primary btn--block" type="submit">Join the team</button>
  </form>
<?php else: ?>
<p class="muted small mb-2">Set a password to finish setting up your account.</p>

<form method="post" action="/invitations/accept">
  <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
  <input type="hidden" name="token" value="<?= e($token) ?>">

  <div class="grid-2">
    <div class="field">
      <label for="first_name">First name</label>
      <input id="first_name" type="text" name="first_name" maxlength="100">
    </div>
    <div class="field">
      <label for="last_name">Last name</label>
      <input id="last_name" type="text" name="last_name" maxlength="100">
    </div>
  </div>

  <div class="field">
    <label for="password">Password</label>
    <input id="password" type="password" name="password" required minlength="12" autocomplete="new-password">
    <div class="hint">At least 12 characters.</div>
  </div>

  <div class="field">
    <label for="password_confirmation">Confirm password</label>
    <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
  </div>

  <button class="btn btn--primary btn--block" type="submit">Join the team</button>
</form>
<?php endif; ?>

<?php $__view->endSection(); ?>
