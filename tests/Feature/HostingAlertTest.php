<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database;
use App\Models\Alert;
use App\Models\NotificationLog;
use App\Models\SecureSetting;
use App\Models\Site;
use App\Models\User;
use App\Services\AlertService;
use App\Services\NotificationService;
use App\Services\ServerProvisionService;
use App\Services\SiteIngestService;
use Tests\TestCase;

/**
 * Aviso "hospedado em outro servidor": o painel recebe a prova de entrega do
 * agente e avisa quando um cliente leva o site para outra hospedagem.
 *
 * Cada chamada a SiteIngestService::store() e uma coleta do agente, com o
 * historico em site_checks - o mesmo caminho da API.
 */
final class HostingAlertTest extends TestCase
{
    private const DOMAIN = 'cliente.exemplo.com.br';

    private int $serverId = 0;

    public function name(): string
    {
        return 'Aviso de site em outra hospedagem';
    }

    protected function setUp(): void
    {
        Database::statement('DELETE FROM servers');
        $this->truncate('secure_settings', 'notification_log');

        $created        = ServerProvisionService::create(['name' => 'VPS dos Clientes'], null);
        $this->serverId = $created['server_id'];
    }

    public function testResultadoDaProvaEhGravadoNoSiteENoHistorico(): void
    {
        $this->coleta('elsewhere', 'a visita nao chegou a este servidor');

        $site = $this->site();
        $this->assertEquals('elsewhere', $site['hosting_status']);
        $this->assertEquals('a visita nao chegou a este servidor', $site['hosting_detail']);

        $check = Database::selectOne('SELECT hosting_status FROM site_checks WHERE site_id = ? ORDER BY id DESC LIMIT 1', [(int) $site['id']]);
        $this->assertEquals('elsewhere', $check['hosting_status']);
    }

    public function testAgenteAntigoSemOCampoNaoAvaliaNada(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->coleta(null);
        }

        $this->assertNull($this->site()['hosting_status']);
        $this->assertNull($this->alertaAberto(), 'Agente anterior a v1.2.4 nao faz a prova: nada para avaliar.');
    }

    public function testValorDesconhecidoEhDescartado(): void
    {
        $this->coleta('talvez');

        $this->assertNull($this->site()['hosting_status'], 'So here, elsewhere e unknown sao aceitos.');
    }

    public function testAvisoSoSaiDepoisDeTresColetasSeguidas(): void
    {
        $this->coleta('elsewhere');
        $this->coleta('elsewhere');

        $this->assertNull($this->alertaAberto(), 'Duas coletas ainda nao bastam: o aviso acusa o cliente.');

        $this->coleta('elsewhere');

        $alerta = $this->alertaAberto();
        $this->assertNotNull($alerta, 'Tres coletas seguidas sem a visita chegar sao prova suficiente.');
        $this->assertEquals('warning', $alerta['severity']);
        $this->assertContainsString('VPS dos Clientes', (string) $alerta['message']);
    }

    public function testColetaSemConclusaoInterrompeASequencia(): void
    {
        // Duas "elsewhere", uma em que o Cloudflare barrou o agente, e mais
        // uma: somam tres, mas nao sao SEGUIDAS.
        $this->coleta('elsewhere');
        $this->coleta('elsewhere');
        $this->coleta('unknown', 'Cloudflare barrou o agente (challenge)');
        $this->coleta('elsewhere');

        $this->assertNull($this->alertaAberto(), 'Sem prova continua, nao se acusa o cliente.');
    }

    public function testVisitaVoltandoAChegarResolveOAlerta(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->coleta('elsewhere');
        }

        $this->assertNotNull($this->alertaAberto());

        $this->coleta('here', 'visita registrada em cliente.exemplo.com.br.access_log');

        $this->assertNull($this->alertaAberto(), 'O site voltou para este servidor: o alerta se resolve sozinho.');
    }

    public function testAvisoSaiUmaVezSoEnquantoOAlertaEstiverAberto(): void
    {
        $this->ativarEmail();

        for ($i = 0; $i < 3; $i++) {
            $this->coleta('elsewhere');
        }

        $this->assertEquals(1, $this->avisosDeHospedagem(), 'O alerta abriu: um aviso.');

        for ($i = 0; $i < 3; $i++) {
            $this->coleta('elsewhere');
        }

        $this->assertEquals(1, $this->avisosDeHospedagem(), 'O alerta continua o mesmo: nenhum aviso novo a cada coleta.');
    }

    public function testAlertaReconhecidoNaoGeraAvisoNovo(): void
    {
        $this->ativarEmail();

        for ($i = 0; $i < 3; $i++) {
            $this->coleta('elsewhere');
        }

        // A mudanca foi combinada: o operador reconhece o alerta.
        Database::statement('DELETE FROM users');
        $operador = User::create([
            'name'          => 'Operador',
            'email'         => 'operador@teste.local',
            'password_hash' => User::hashPassword('SenhaDeTeste@2026'),
            'role'          => 'admin',
            'status'        => 'active',
        ]);

        AlertService::acknowledge((int) $this->alertaAberto()['id'], $operador);

        for ($i = 0; $i < 3; $i++) {
            $this->coleta('elsewhere');
        }

        $this->assertEquals(1, $this->avisosDeHospedagem(), 'Reconhecer e o jeito de calar este aviso.');
        $this->assertEquals('acknowledged', $this->alertaAberto()['status']);
    }

    public function testJanelaDoOfflineNaoCalaOAvisoDeHospedagem(): void
    {
        $this->ativarEmail();
        $this->coleta('elsewhere');
        $siteId = (int) $this->site()['id'];

        // O site caiu horas antes e o aviso de offline saiu. Isso nao pode
        // impedir o aviso de mudanca de hospedagem, que e outro assunto.
        Database::statement(
            "INSERT INTO notification_log (channel, event, site_id, domain, recipient, status, created_at)
             VALUES ('email', 'site_offline', ?, ?, 'a@x.com.br', 'sent', DATE_SUB(NOW(), INTERVAL 10 MINUTE))",
            [$siteId, self::DOMAIN]
        );

        $resultado = NotificationService::siteHostedElsewhere($siteId, self::DOMAIN, 'VPS dos Clientes');

        $this->assertNotEquals('skipped', $resultado['email']);
    }

    public function testSiteRemovidoDoServidorEncerraOAlerta(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->coleta('elsewhere');
        }

        $this->assertNotNull($this->alertaAberto());

        // O operador apagou a copia antiga no painel de hospedagem: o
        // dominio some da lista do agente.
        SiteIngestService::store($this->serverId, [['domain' => 'outro.exemplo.com.br', 'http_status' => 200]]);

        $this->assertNull($this->alertaAberto(), 'Copia apagada: nao ha mais o que avisar.');
    }

    public function testPaginaDoSiteMostraOAvisoEOEstado(): void
    {
        Database::statement('DELETE FROM users');
        $admin = User::create([
            'name'          => 'Admin',
            'email'         => 'admin@teste.local',
            'password_hash' => User::hashPassword('SenhaDeTeste@2026'),
            'role'          => 'admin',
            'status'        => 'active',
        ]);
        $this->loginAs($admin);

        $this->coleta('elsewhere');
        $pagina = $this->request('GET', '/sites/' . (int) $this->site()['id']);

        $this->assertStatus(200, $pagina);
        $this->assertContainsString('não estão chegando a este servidor', $pagina->content());

        $this->coleta('unknown', 'Cloudflare barrou o agente (challenge)');
        $pagina = $this->request('GET', '/sites/' . (int) $this->site()['id']);

        $this->assertNotContainsString('não estão chegando a este servidor', $pagina->content());
        $this->assertContainsString('hospedagem não confirmada', $pagina->content());
        $this->assertContainsString('Cloudflare barrou o agente', $pagina->content(), 'O motivo aparece para o operador.');
    }

    // -----------------------------------------------------------------
    // Auxiliares
    // -----------------------------------------------------------------

    /** Uma coleta do agente para o dominio de teste. */
    private function coleta(?string $hosting, ?string $detail = null): void
    {
        $site = ['domain' => self::DOMAIN, 'http_status' => 200, 'response_time' => 300];

        if ($hosting !== null) {
            $site['hosting']        = $hosting;
            $site['hosting_detail'] = $detail ?? $hosting;
        }

        SiteIngestService::store($this->serverId, [$site]);
    }

    /** @return array<string,mixed> */
    private function site(): array
    {
        $site = Site::findByServerAndDomain($this->serverId, self::DOMAIN);
        $this->assertNotNull($site);

        return $site;
    }

    /** @return array<string,mixed>|null */
    private function alertaAberto(): ?array
    {
        return Alert::findOpenByFingerprint(
            Alert::fingerprint(Alert::TYPE_SITE_HOSTED_ELSEWHERE, $this->serverId, (int) $this->site()['id'])
        );
    }

    private function avisosDeHospedagem(): int
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM notification_log WHERE event = ? AND channel = ?',
            [NotificationLog::EVENT_SITE_HOSTED_ELSEWHERE, 'email']
        );
    }

    /** SMTP apontado para uma porta fechada: o envio falha, mas fica registrado. */
    private function ativarEmail(): void
    {
        SecureSetting::save(SecureSetting::SCOPE_EMAIL, [
            'enabled'    => '1',
            'smtp_host'  => '127.0.0.1',
            'smtp_port'  => '2525',
            'recipients' => 'a@x.com.br',
        ]);
    }
}
