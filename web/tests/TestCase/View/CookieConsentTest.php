<?php
declare(strict_types=1);

namespace App\Test\TestCase\View;

use Cake\TestSuite\TestCase;

/**
 * CookieConsent v3.3.1 auto-hébergé : vérifications statiques du
 * premier affichage (boutons français au même niveau), du refus, de la
 * personnalisation, de la réouverture (« Gérer mes cookies »), du
 * blocage de Chart.js (jsDelivr) avant accord et du retrait effectif.
 */
class CookieConsentTest extends TestCase
{
    private string $webDir;
    private string $rootDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->webDir = dirname(__DIR__, 3);
        $this->rootDir = dirname($this->webDir);
    }

    private function read(string $path): string
    {
        $this->assertFileExists($path);

        return (string)file_get_contents($path);
    }

    public function testVendoredAssetsPinnedAndLicensed(): void
    {
        $vendor = $this->webDir . '/webroot/vendor/cookieconsent-3.3.1';
        $this->assertFileExists($vendor . '/cookieconsent.umd.js');
        $this->assertFileExists($vendor . '/cookieconsent.css');
        $license = $this->read($vendor . '/LICENSE');
        $this->assertStringContainsString('MIT License', $license);
        $this->assertStringContainsString('Orest Bida', $license);
    }

    public function testConfigFrenchEqualButtonsSixMonths(): void
    {
        $config = $this->read($this->webDir . '/webroot/js/cookieconsent-config.js');
        // Choix conservé 182 jours, mode opt-in (rien avant accord).
        $this->assertStringContainsString('expiresAfterDays: 182', $config);
        $this->assertStringContainsString("mode: 'opt-in'", $config);
        $this->assertStringContainsString('manageScriptTags: true', $config);
        // Boutons au même niveau, en français.
        $this->assertStringContainsString('equalWeightButtons: true', $config);
        $this->assertStringContainsString("'Tout refuser'", $config);
        $this->assertStringContainsString("'Personnaliser'", $config);
        $this->assertStringContainsString("'Tout accepter'", $config);
        // Catégories fondées sur l'audit : nécessaires verrouillés,
        // contenu externe (Chart.js/jsDelivr) désactivé par défaut,
        // aucune catégorie d'audience/publicité/réseaux sociaux.
        $this->assertStringContainsString('necessary:', $config);
        $this->assertStringContainsString('readOnly: true', $config);
        $this->assertStringContainsString('external:', $config);
        $this->assertStringNotContainsString('analytics:', $config);
        $this->assertStringNotContainsString('publicite:', $config);
        // Retrait effectif : rechargement au changement de catégorie.
        $this->assertStringContainsString('onChange', $config);
        $this->assertStringContainsString('reloadIfExternalChanged', $config);
        // Aucun CDN pour la bibliothèque elle-même (jsDelivr n'est cité
        // qu'en texte, pour décrire Chart.js).
        $this->assertStringNotContainsString('https://cdn', $config);
    }

    public function testButtonOrderCss(): void
    {
        $css = $this->read($this->webDir . '/webroot/css/cookieconsent-site.css');
        $this->assertStringContainsString('[data-role="necessary"]', $css);
        $this->assertStringContainsString('[data-role="show"]', $css);
        $this->assertStringContainsString('[data-role="all"]', $css);
        // Ordre Tout refuser (1), Personnaliser (2), Tout accepter (3).
        $this->assertLessThan(
            strpos($css, '[data-role="show"]'),
            strpos($css, '[data-role="necessary"]')
        );
        $this->assertLessThan(
            strpos($css, '[data-role="all"]'),
            strpos($css, '[data-role="show"]')
        );
    }

    public function testLayoutLoadsLocalAssetsAndManageLink(): void
    {
        $layout = $this->read($this->webDir . '/templates/layout/default.php');
        $this->assertStringContainsString('/vendor/cookieconsent-3.3.1/cookieconsent.css', $layout);
        $this->assertStringContainsString('/vendor/cookieconsent-3.3.1/cookieconsent.umd.js', $layout);
        $this->assertStringContainsString('cookieconsent-config', $layout);
        $this->assertStringContainsString('cookieconsent-site', $layout);
        // Lien permanent de réouverture des préférences.
        $this->assertStringContainsString('data-cc="show-preferencesModal"', $layout);
        $this->assertStringContainsString('Gérer mes cookies', $layout);
        // Aucun CDN dans le layout.
        $this->assertStringNotContainsString('cdn.jsdelivr', $layout);
        $this->assertStringNotContainsString('https://cdn', $layout);
        // La bibliothèque est chargée après les scripts de page, pour
        // pouvoir bloquer ceux marqués data-category (page Salaire).
        $this->assertLessThan(
            strpos($layout, 'cookieconsent.umd.js'),
            strpos($layout, "fetch('script')")
        );
    }

    public function testSalaryChartBlockedBeforeConsent(): void
    {
        $salary = $this->read($this->webDir . '/templates/Salary/index.php');
        // Chart.js n'est référencé qu'en data-src bloqué, jamais en src
        // directement exécutable avant accord.
        $this->assertStringContainsString(
            '<script type="text/plain" data-category="external" '
            . 'data-src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>',
            $salary
        );
        $this->assertStringContainsString(
            '<script type="text/plain" data-category="external">',
            $salary
        );
        $this->assertStringNotContainsString('<script src="https://cdn.jsdelivr.net', $salary);
        // Message explicatif + réouverture tant que le graphique est bloqué.
        $this->assertStringContainsString('salaryChartBlocked', $salary);
        $this->assertStringContainsString('Gérer mes cookies', $salary);
    }

    public function testReadmeDocumentsCookies(): void
    {
        $readme = $this->read($this->rootDir . '/README.md');
        $this->assertStringContainsString('CookieConsent', $readme);
        $this->assertStringContainsString('3.3.1', $readme);
        $this->assertStringContainsString('cookieconsent-3.3.1', $readme);
        $this->assertStringContainsString('Gérer mes cookies', $readme);
        $this->assertStringContainsString('182 days', $readme);
    }
}
