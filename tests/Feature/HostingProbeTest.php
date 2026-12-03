<?php

declare(strict_types=1);

namespace Tests\Feature;

use Agent\HostingProbeService;
use Agent\HttpCheckService;
use Agent\Logger;
use Tests\TestCase;

require_once \BASE_PATH . '/agent/lib/Logger.php';
require_once \BASE_PATH . '/agent/lib/HttpCheckService.php';
require_once \BASE_PATH . '/agent/lib/HostingProbeService.php';

/**
 * Prova de entrega do agente: a visita ao dominio chegou a ESTE servidor?
 *
 * Roda o HostingProbeService de verdade contra logs de acesso falsos, numa
 * pasta temporaria com a mesma estrutura dos paineis (CyberPanel em
 * /home/<dono>/logs, aaPanel em /www/wwwlogs). A rede nao entra: o resultado
 * do HttpCheckService e montado a mao, como ele chegaria.
 */
final class HostingProbeTest extends TestCase
{
    private string $root = '';

    private HostingProbeService $probe;

    public function name(): string
    {
        return 'Prova de entrega (agente)';
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cvps-probe-' . bin2hex(random_bytes(4));

        mkdir($this->root . '/home/loja.com.br/logs', 0777, true);
        mkdir($this->root . '/www/wwwlogs', 0777, true);
        mkdir($this->root . '/agentlogs', 0777, true);

        // Um site CyberPanel, um aaPanel+OLS e o error_log, que nao e acesso.
        file_put_contents($this->root . '/home/loja.com.br/logs/loja.com.br.access_log', "linha antiga\n");
        file_put_contents($this->root . '/home/loja.com.br/logs/loja.com.br.error_log', '');
        file_put_contents($this->root . '/www/wwwlogs/blog.com.br_ols.access_log', "linha antiga\n");

        // Espera zero: o teste escreve no log antes de chamar verify().
        $this->probe = new HostingProbeService(
            new Logger($this->root . '/agentlogs'),
            0,
            0,
            [
                $this->root . '/home/*/logs/*access_log',
                $this->root . '/www/wwwlogs/*access_log',
                $this->root . '/www/wwwlogs/*.log',
            ]
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    // -----------------------------------------------------------------
    // Os tres resultados
    // -----------------------------------------------------------------

    public function testVisitaNoLogEhHospedadoAqui(): void
    {
        $snapshot = $this->probe->snapshot();
        $site     = $this->checked('loja.com.br', 200);

        $this->appendVisit('/home/loja.com.br/logs/loja.com.br.access_log', $site['probe_token']);

        $result = $this->probe->verify([$site], $snapshot)[0];

        $this->assertEquals('here', $result['hosting']);
        $this->assertContainsString('loja.com.br.access_log', (string) $result['hosting_detail']);
    }

    public function testSiteRespondeMasVisitaNaoChegaEhOutraHospedagem(): void
    {
        $snapshot = $this->probe->snapshot();

        // O site respondeu 200 - de outro servidor - e nada chegou ao log daqui.
        $this->appendVisit('/home/loja.com.br/logs/loja.com.br.access_log', 'visitante comum');

        $result = $this->probe->verify([$this->checked('loja.com.br', 200)], $snapshot)[0];

        $this->assertEquals('elsewhere', $result['hosting'], 'Este e exatamente o caso que o aviso existe para pegar.');
    }

    public function testSoOTrechoNovoDoLogConta(): void
    {
        $site = $this->checked('loja.com.br', 200);

        // O codigo ja estava no log ANTES do snapshot: nao e a visita deste
        // ciclo, e ler o log inteiro a cada coleta pesaria no disco.
        $this->appendVisit('/home/loja.com.br/logs/loja.com.br.access_log', $site['probe_token']);
        $snapshot = $this->probe->snapshot();

        $result = $this->probe->verify([$site], $snapshot)[0];

        $this->assertEquals('elsewhere', $result['hosting']);
    }

    public function testRedirecionamentoParaOutroSiteDoMesmoServidorContaComoAqui(): void
    {
        $snapshot = $this->probe->snapshot();
        $site     = $this->checked('loja.com.br', 200);

        // Dominio antigo que redireciona para o novo, no mesmo servidor: a
        // visita termina no log do outro site, mas termina AQUI.
        $this->appendVisit('/www/wwwlogs/blog.com.br_ols.access_log', $site['probe_token']);

        $result = $this->probe->verify([$site], $snapshot)[0];

        $this->assertEquals('here', $result['hosting']);
    }

    public function testLogRotacionadoNoMeioDoCicloAindaEhLido(): void
    {
        $arquivo = '/home/loja.com.br/logs/loja.com.br.access_log';
        file_put_contents($this->root . $arquivo, str_repeat("linha antiga\n", 200));

        $snapshot = $this->probe->snapshot();
        $site     = $this->checked('loja.com.br', 200);

        // Rotacao: o arquivo volta a zero e a visita entra no arquivo novo,
        // que e MENOR que o tamanho anotado no snapshot.
        file_put_contents($this->root . $arquivo, '');
        $this->appendVisit($arquivo, $site['probe_token']);

        $result = $this->probe->verify([$site], $snapshot)[0];

        $this->assertEquals('here', $result['hosting']);
    }

    // -----------------------------------------------------------------
    // Quando nao da para concluir: nunca "elsewhere" sem prova
    // -----------------------------------------------------------------

    public function testDesafioDoCloudflareNaoConclui(): void
    {
        $snapshot = $this->probe->snapshot();
        $site     = $this->checked('loja.com.br', 403, ['cf_mitigated' => 'challenge']);

        $result = $this->probe->verify([$site], $snapshot)[0];

        $this->assertEquals('unknown', $result['hosting']);
        $this->assertContainsString('Cloudflare', (string) $result['hosting_detail']);
    }

    public function testRespostaDoCacheDoCloudflareNaoConclui(): void
    {
        $snapshot = $this->probe->snapshot();
        $site     = $this->checked('loja.com.br', 200, ['cf_cache_status' => 'HIT']);

        $result = $this->probe->verify([$site], $snapshot)[0];

        $this->assertEquals('unknown', $result['hosting'], 'Resposta do cache nao passa pela origem: ausencia no log nao prova nada.');
    }

    public function testErroHttpSemRegistroNaoConclui(): void
    {
        $snapshot = $this->probe->snapshot();

        // Um 403/526 pode ter sido gerado pelo proprio Cloudflare.
        $result = $this->probe->verify([$this->checked('loja.com.br', 403)], $snapshot)[0];

        $this->assertEquals('unknown', $result['hosting']);
    }

    public function testSiteSemLogProprioNaoConclui(): void
    {
        $snapshot = $this->probe->snapshot();

        // Ninguem grava log para este dominio: ausencia nao prova mudanca.
        $result = $this->probe->verify([$this->checked('semlog.com.br', 200)], $snapshot)[0];

        $this->assertEquals('unknown', $result['hosting']);
        $this->assertContainsString('log de acesso do site', (string) $result['hosting_detail']);
    }

    public function testSiteSemRespostaNaoConclui(): void
    {
        $snapshot = $this->probe->snapshot();

        $result = $this->probe->verify([$this->checked('loja.com.br', null)], $snapshot)[0];

        $this->assertEquals('unknown', $result['hosting'], 'Site fora do ar e assunto do alerta de offline.');
    }

    public function testCamposInternosNaoVaoAoPainel(): void
    {
        $snapshot = $this->probe->snapshot();
        $site     = $this->checked('loja.com.br', 200, ['cf_cache_status' => 'DYNAMIC', 'cf_mitigated' => null]);

        $result = $this->probe->verify([$site], $snapshot)[0];

        foreach (['probe_token', 'cf_cache_status', 'cf_mitigated'] as $campo) {
            $this->assertFalse(\array_key_exists($campo, $result), "O campo interno {$campo} nao pode ir ao painel.");
        }

        $this->assertEquals('loja.com.br', $result['domain'], 'O resto do resultado da verificacao fica intacto.');
    }

    // -----------------------------------------------------------------
    // Auxiliares
    // -----------------------------------------------------------------

    /**
     * Resultado do HttpCheckService para um dominio.
     *
     * @param  array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function checked(string $domain, ?int $httpStatus, array $extra = []): array
    {
        return $extra + [
            'domain'          => $domain,
            'http_status'     => $httpStatus,
            'probe_token'     => HttpCheckService::PROBE_PREFIX . bin2hex(random_bytes(8)),
            'cf_cache_status' => null,
            'cf_mitigated'    => null,
        ];
    }

    /** Acrescenta uma linha no formato de log de acesso do OpenLiteSpeed. */
    private function appendVisit(string $relativePath, string $userAgent): void
    {
        file_put_contents(
            $this->root . $relativePath,
            sprintf(
                "\"203.0.113.9 - - [%s] \"GET / HTTP/2\" 200 5120 \"-\" \"ControleVPS-Agent/1.0 (+monitoramento) %s\"\"\n",
                date('d/M/Y:H:i:s O'),
                $userAgent
            ),
            FILE_APPEND
        );
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
