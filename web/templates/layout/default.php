<?php
/**
 * @var \Cake\View\View $this
 * @var int|null $currentUserId
 * @var string|null $currentUserEmail
 */
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <?= $this->Html->charset() ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mon Budget — <?= h($this->fetch('title')) ?></title>
    <?= $this->Html->meta('icon') ?>
    <?= $this->Html->css(['normalize.min', 'milligram.min', 'app']) ?>
    <?= $this->Html->css('/vendor/cookieconsent-3.3.1/cookieconsent.css') ?>
    <?= $this->Html->css('cookieconsent-site') ?>
    <?= $this->fetch('meta') ?>
    <?= $this->fetch('css') ?>
</head>
<body>
    <nav class="topbar">
        <?= $this->Html->link('Mon Budget', '/', ['class' => 'brand']) ?>
        <?php if (!empty($currentUserId)) : ?>
            <?= $this->Html->link('Accueil', ['controller' => 'Dashboard', 'action' => 'index']) ?>
            <?= $this->Html->link('Nouveau mois', ['controller' => 'Imports', 'action' => 'add']) ?>
            <?= $this->Html->link('Relevés', ['controller' => 'Statements', 'action' => 'index']) ?>
            <?= $this->Html->link('Salaire', ['controller' => 'Salary', 'action' => 'index']) ?>
            <?= $this->Html->link('Règles', ['controller' => 'Rules', 'action' => 'index']) ?>
            <span class="spacer"></span>
            <span class="who"><?= h($currentUserEmail) ?></span>
            <?= $this->Form->postLink('Déconnexion', ['controller' => 'Users', 'action' => 'logout'], ['class' => 'button button-outline button-small']) ?>
        <?php else : ?>
            <span class="spacer"></span>
            <?= $this->Html->link('Connexion', ['controller' => 'Users', 'action' => 'login']) ?>
            <?= $this->Html->link('Créer un compte', ['controller' => 'Users', 'action' => 'signup']) ?>
        <?php endif; ?>
    </nav>
    <main class="container">
        <?= $this->Flash->render() ?>
        <?= $this->fetch('content') ?>
    </main>
    <footer class="site-footer">
        <p class="security-note">Sécurité : vos données budget ne sont pas mises en cache
            dans le navigateur (pages privées, « no-store ») et le fichier de relevé
            n’est pas conservé après analyse. Ne saisissez jamais vos identifiants
            bancaires ici : seul le relevé que vous déposez vous-même est utilisé.
            Déconnectez-vous sur un appareil partagé.</p>
        <a href="#" data-cc="show-preferencesModal">Gérer mes cookies</a>
    </footer>
    <?= $this->fetch('script') ?>
    <?php // CookieConsent auto-hébergé (aucun CDN), chargé après les scripts
          // de page pour pouvoir bloquer ceux marqués data-category. ?>
    <?= $this->Html->script('/vendor/cookieconsent-3.3.1/cookieconsent.umd.js') ?>
    <?= $this->Html->script('cookieconsent-config') ?>
</body>
</html>
