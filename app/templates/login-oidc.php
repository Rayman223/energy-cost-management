<?php

declare(strict_types=1);

/**
 * Template page de connexion OpenID Connect : un bouton « Se connecter avec
 * <fournisseur> » par IdP activé pour lancer la connexion via /auth/login.
 *
 * @var string                                          $next      Cible interne post-connexion (déjà validée).
 * @var list<array{key: string, label: string}> $providers Fournisseurs activés.
 * @var bool                                            $showRemember Option disponible en HTTPS.
 * @var list<string>                                    $available Locales proposées dans le sélecteur de langue.
 */
?>
<!doctype html>
<html lang="<?= $this->e($this->locale()) ?>">
<head>
<?= $this->partial('_head', [
    'title' => $this->t('auth.sign_in') . ' — ' . $this->t('app.title'),
    'css'   => ['assets/css/login.css', 'assets/css/lang-switcher.css'],
]) ?>
</head>
<body>
  <div class="box">
    <h1><?= $this->te('auth.heading') ?></h1>

    <?php if ($providers === []): ?>
      <p><?= $this->te('auth.no_provider') ?></p>
    <?php else: ?>
      <?php if (count($providers) > 1): ?>
        <p class="login-choose"><?= $this->te('auth.choose_provider') ?></p>
      <?php endif; ?>
      <form method="post" action="<?= $this->e($this->url('auth/login')) ?>">
        <?= \App\Security\Csrf::field() ?>
        <input type="hidden" name="next" value="<?= $this->e($next) ?>">
        <?php if ($showRemember): ?>
          <label class="login-remember">
            <input type="checkbox" name="remember_login" value="1" autocomplete="off">
            <?= $this->te('auth.remember_login') ?>
          </label>
        <?php endif; ?>
        <?php foreach ($providers as $p): ?>
          <button type="submit" class="btn-provider" name="provider" value="<?= $this->e($p['key']) ?>">
            <?= $this->partial('oidc-provider-icon', ['key' => $p['key']]) ?>
            <span><?= $this->te('auth.signin_with', ['provider' => $p['label']]) ?></span>
          </button>
        <?php endforeach; ?>
      </form>
    <?php endif; ?>

    <p class="login-legal">
      <?= $this->te('account.rgpd_hint') ?>
      <br>
      <a href="<?= $this->e($this->url('terms')) ?>"><?= $this->te('legal.terms') ?></a>
      &middot;
      <a href="<?= $this->e($this->url('privacy')) ?>"><?= $this->te('legal.privacy') ?></a>
      &middot;
      <a href="<?= $this->e($this->url('cookies')) ?>"><?= $this->te('legal.cookies') ?></a>
      &middot;
      <a href="<?= $this->e($this->url('legal-notice')) ?>"><?= $this->te('legal.notice') ?></a>
    </p>

    <?php /* <div> et non <p> : <details> n'est pas du contenu de phrasé, un <p> serait auto-fermé avant. */ ?>
    <div class="login-langs"><?= $this->partial('_lang-switcher', [
        'available' => $available,
        'direction' => 'up',
        'params'    => ['next' => $next],
    ]) ?></div>
  </div>
<script defer src="<?= \App\Support\Assets::url('assets/js/lang-switcher.js') ?>"></script>
</body>
</html>
