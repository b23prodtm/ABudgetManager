<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Service\DashboardBuilder;
use App\Service\Money;
use App\Service\SalaryTrend;
use App\Service\StatementTotals;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Budget simulation on SYNTHETIC data only.
 *
 * No real bank statement, account number or bank credential may ever be
 * used here: a real statement is only ever provided by the user herself
 * inside the app, and is never committed to the repository.
 *
 * Covers what BudgetFlowTest did not assert: exact simulated totals
 * (closing balance, expenses, remaining-to-live), negative remaining,
 * authorised-overdraft boundaries, salary forecast, per-user isolation
 * of the dashboard, and the private/no-store cache policy with its
 * security notice on the page.
 */
class BudgetSimulationTest extends TestCase
{
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'settings', 'categories', 'rules', 'statements', 'transactions', 'salary_entries', 'imports'] as $t) {
            $this->getTableLocator()->get('Users')->getConnection()->execute("DELETE FROM $t");
        }
        $this->enableCsrfToken();
        $this->enableSecurityToken();
    }

    private function signup(string $email = 'sim@example.test'): void
    {
        $this->post('/signup', ['email' => $email, 'password' => 'secret-pass-1', 'password_confirm' => 'secret-pass-1']);
        $user = $this->fetchTable('Users')->find()->where(['email' => $email])->firstOrFail();
        $this->session(['Auth' => ['id' => $user->id, 'email' => $email]]);
    }

    /**
     * Simulate one month: paste a synthetic statement, review, validate.
     *
     * @param array<int, array<string, string>> $lines review lines
     * @param array<string, string> $upload extra upload fields
     * @param array<string, string> $salary salary review fields
     */
    private function simulateMonth(string $csv, array $lines, array $upload = [], array $salary = []): void
    {
        $this->post('/uploads/new', $upload + ['month' => '2026-05', 'statement_text' => $csv]);
        $import = $this->fetchTable('Imports')->find()->where(['status' => 'draft'])->orderBy(['id' => 'DESC'])->firstOrFail();
        $this->assertRedirectContains('/uploads/' . $import->id . '/review');
        $payload = ['validate' => '1', 'lines' => $lines];
        if ($salary !== []) {
            $payload['salary'] = $salary;
        }
        $this->post('/uploads/' . $import->id . '/review', $payload);
        $this->assertRedirectContains('/dashboard');
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardData(): array
    {
        $userId = (int)$this->fetchTable('Users')->find()->select(['id'])->orderBy(['id' => 'DESC'])->firstOrFail()->id;
        $statement = $this->fetchTable('Statements')->find()->where(['user_id' => $userId])
            ->orderBy(['id' => 'DESC'])->firstOrFail();

        return (new DashboardBuilder())->build($userId, $statement);
    }

    public function testSimulatedMonthExactTotals(): void
    {
        $this->signup();
        $cats = array_flip($this->fetchTable('Categories')->find('list')->toArray());
        $csv = "02/05/2026;CARTE LIDL SYNTHETIQUE;45,10;\n"
            . "04/05/2026;MYSTERY SYNTHETIQUE;20,00;\n"
            . "05/05/2026;VIR SALAIRE SYNTHETIQUE;;1 500,00\n";
        $this->simulateMonth($csv, [
            ['booked_on' => '02/05/2026', 'label' => 'CARTE LIDL SYNTHETIQUE', 'debit' => '45,10', 'credit' => '', 'category_id' => $cats['Courses']],
            ['booked_on' => '04/05/2026', 'label' => 'MYSTERY SYNTHETIQUE', 'debit' => '20,00', 'credit' => '', 'category_id' => ''],
            ['booked_on' => '05/05/2026', 'label' => 'VIR SALAIRE SYNTHETIQUE', 'debit' => '', 'credit' => '1 500,00', 'category_id' => $cats['Salaire']],
        ], ['opening_balance' => '100,00'], ['net_paid' => '1 500,00', 'net_social' => '1 500,00', 'income_tax_withheld' => '', 'panier' => '']);

        $data = $this->dashboardData();
        // opening 100,00 - debits 65,10 + credits 1 500,00 = 1 534,90
        $this->assertSame(['debits' => 6510, 'credits' => 150000, 'closing' => 153490], $data['totals']);
        $this->assertSame('green', $data['level']);
        // expenses = classified 45,10 + unclassified 20,00 (salary excluded)
        $this->assertSame(6510, $data['totalExpenses']);
        $this->assertSame(150000, $data['salaryReceived']);
        $this->assertSame(150000, $data['netIncome']);
        $this->assertSame(143490, $data['remaining']);

        $this->get('/dashboard');
        $this->assertResponseOk();
        $this->assertResponseContains(Money::format(143490));
        $this->assertResponseContains(Money::format(153490));
    }

    public function testSimulatedNegativeRemainingAndOverdraftExceeded(): void
    {
        $this->signup();
        $cats = array_flip($this->fetchTable('Categories')->find('list')->toArray());
        $csv = "02/05/2026;DEPENSE SYNTHETIQUE;350,00;\n05/05/2026;VIR SALAIRE SYNTHETIQUE;;200,00\n";
        $this->simulateMonth($csv, [
            ['booked_on' => '02/05/2026', 'label' => 'DEPENSE SYNTHETIQUE', 'debit' => '350,00', 'credit' => '', 'category_id' => $cats['Courses']],
            ['booked_on' => '05/05/2026', 'label' => 'VIR SALAIRE SYNTHETIQUE', 'debit' => '', 'credit' => '200,00', 'category_id' => $cats['Salaire']],
        ], ['opening_balance' => '0,00', 'overdraft' => '100,00'], ['net_paid' => '200,00', 'net_social' => '200,00', 'income_tax_withheld' => '', 'panier' => '']);

        $data = $this->dashboardData();
        $this->assertSame(-15000, $data['totals']['closing']);
        $this->assertSame('red', $data['level']); // beyond the 100,00 authorised overdraft
        $this->assertSame(-15000, $data['remaining']);

        $this->get('/dashboard');
        $this->assertResponseContains('Reste à vivre négatif');
        $this->assertResponseContains('au-delà du découvert autorisé');
    }

    public function testOverdraftBoundariesAndControlTotals(): void
    {
        $this->assertSame('green', StatementTotals::balanceLevel(0, 10000));
        $this->assertSame('orange', StatementTotals::balanceLevel(-1, 10000));
        $this->assertSame('orange', StatementTotals::balanceLevel(-10000, 10000));
        $this->assertSame('red', StatementTotals::balanceLevel(-10001, 10000));

        $computed = StatementTotals::compute(10000, [
            ['debit_cents' => 6510, 'credit_cents' => 0],
            ['debit_cents' => 0, 'credit_cents' => 150000],
        ]);
        $this->assertSame(['debits' => 6510, 'credits' => 150000, 'closing' => 153490], $computed);
        $this->assertSame([], StatementTotals::controlMismatches(
            ['debits' => 6510, 'credits' => 150000, 'closing' => 153490],
            $computed
        ));
        $mismatch = StatementTotals::controlMismatches(
            ['debits' => 7000, 'credits' => null, 'closing' => null],
            $computed
        );
        $this->assertCount(1, $mismatch);
        $this->assertStringContainsString('Total des débits', $mismatch[0]);
    }

    public function testSalaryForecastSimulation(): void
    {
        $trend = SalaryTrend::compute([
            ['month' => '2026-01-01', 'net_paid' => 100000],
            ['month' => '2026-02-01', 'net_paid' => 110000],
            ['month' => '2026-03-01', 'net_paid' => 120000],
        ]);
        $this->assertSame(10000.0, $trend['slope']);
        $this->assertEqualsWithDelta(130000.0, $trend['forecast'][0]['value'], 0.01);
        $this->assertTrue($trend['unreliable']); // fewer than 6 months
    }

    public function testDashboardIsPrivatePerUserAndNotCached(): void
    {
        $this->signup('a@example.test');
        $csv = "02/05/2026;LABEL-SYNTHETIQUE-PRIVE;10,00;\n";
        $this->simulateMonth($csv, [
            ['booked_on' => '02/05/2026', 'label' => 'LABEL-SYNTHETIQUE-PRIVE', 'debit' => '10,00', 'credit' => '', 'category_id' => ''],
        ]);

        $this->get('/dashboard');
        $this->assertResponseOk();
        $this->assertResponseContains('LABEL-SYNTHETIQUE-PRIVE');
        // Private user pages must never be stored by browser/proxy cache.
        $this->assertStringContainsString('no-store', $this->_response->getHeaderLine('Cache-Control'));
        $this->assertStringContainsString('private', $this->_response->getHeaderLine('Cache-Control'));
        // Security/cache notice is visible on the page.
        $this->assertResponseContains('ne sont pas mises en cache');
        $this->assertResponseContains('identifiants');

        $this->get('/uploads/new');
        $this->assertResponseOk();
        $this->assertResponseContains('aucun identifiant bancaire ne vous sera jamais demandé');
        $this->assertStringContainsString('no-store', $this->_response->getHeaderLine('Cache-Control'));

        // Another user sees neither the label nor the statement.
        $this->post('/logout');
        $this->_session = [];
        $this->signup('b@example.test');
        $this->get('/dashboard');
        $this->assertResponseOk();
        $this->assertResponseNotContains('LABEL-SYNTHETIQUE-PRIVE');
        $this->assertResponseContains('Aucun relevé pour l’instant');
    }

    public function testNoBrowserStorageOfBudgetData(): void
    {
        $webDir = dirname(__DIR__, 3);
        foreach ([
            '/templates/layout/default.php',
            '/templates/Dashboard/index.php',
            '/templates/Imports/add.php',
            '/webroot/js/cookieconsent-config.js',
        ] as $rel) {
            $src = (string)file_get_contents($webDir . $rel);
            // Mentions in comments/notices are fine; actual storage is not.
            $this->assertStringNotContainsString('localStorage.setItem', $src, $rel);
            $this->assertStringNotContainsString('sessionStorage.setItem', $src, $rel);
            $this->assertStringNotContainsString('indexedDB', $src, $rel);
        }
        $layout = (string)file_get_contents($webDir . '/templates/layout/default.php');
        $this->assertStringContainsString('no-store', $layout);
        $this->assertStringContainsString('identifiants', $layout);
    }
}
