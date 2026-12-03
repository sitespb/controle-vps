<?php

declare(strict_types=1);

namespace Agent;

/**
 * Prova de entrega: a visita ao dominio chegou a ESTE servidor?
 *
 * ---------------------------------------------------------------------------
 * O PROBLEMA
 * ---------------------------------------------------------------------------
 * O HttpCheckService pergunta "o site responde?". Quando um cliente leva o
 * site para outra hospedagem - ou troca a origem no Cloudflare -, o site
 * continua respondendo, so que de outro servidor, e o painel segue mostrando
 * "online" para uma copia que ninguem mais visita. Com o Cloudflare na frente
 * nem o IP ajuda: ele e sempre o do Cloudflare.
 *
 * ---------------------------------------------------------------------------
 * COMO FUNCIONA
 * ---------------------------------------------------------------------------
 *   1. snapshot(): antes das verificacoes, anota o tamanho de cada log de
 *      acesso do servidor.
 *   2. O HttpCheckService visita cada dominio com um codigo unico no
 *      User-Agent (HttpCheckService::PROBE_PREFIX).
 *   3. verify(): le APENAS o que foi acrescentado aos logs desde o snapshot e
 *      procura os codigos. Achou => a visita chegou aqui. Nao achou => foi
 *      atendida em outro lugar.
 *
 * Ler so o trecho novo, e nao o log inteiro, importa: ha servidor com dezenas
 * de logs de varios MB e disco lento, e a etapa de sites ja e a mais pesada.
 *
 * O codigo e procurado em TODOS os logs, nao so no do dominio: um
 * redirecionamento para outro site deste mesmo servidor (dominio antigo ->
 * dominio novo) termina aqui, e isso e "hospedado aqui".
 *
 * ---------------------------------------------------------------------------
 * QUANDO NAO DA PARA CONCLUIR
 * ---------------------------------------------------------------------------
 * "Nao achei o codigo" so vira `elsewhere` quando a ausencia prova algo. Vira
 * `unknown` - e o painel nao avisa - quando:
 *   - o site nao respondeu (o alerta de offline cuida disso);
 *   - o Cloudflare desafiou o agente (cf-mitigated) ou respondeu do cache;
 *   - a resposta foi 4xx/5xx: pode ter sido gerada pelo proprio Cloudflare;
 *   - o dominio nao tem log de acesso proprio aqui: sem log, ausencia nao
 *     prova nada.
 * Afirmar "mudou de hospedagem" sem prova seria pior que nao afirmar: o
 * operador iria cobrar o cliente por engano.
 */
final class HostingProbeService
{
    public const HERE      = 'here';
    public const ELSEWHERE = 'elsewhere';
    public const UNKNOWN   = 'unknown';

    /**
     * Onde cada painel grava o log de acesso de cada site.
     *
     *   CyberPanel (OLS)    /home/<dono>/logs/<dominio>.access_log
     *   aaPanel + OLS       /www/wwwlogs/<dominio>_ols.access_log
     *   aaPanel + Nginx     /www/wwwlogs/<dominio>.log
     *   aaPanel + Apache    /www/wwwlogs/<dominio>-access_log
     *
     * @var array<int,string>
     */
    public const DEFAULT_PATTERNS = [
        '/home/*/logs/*access_log',
        '/www/wwwlogs/*access_log',
        '/www/wwwlogs/*.log',
    ];

    /** Sufixos que ligam um arquivo de log ao seu dominio. */
    private const OWN_LOG_SUFFIXES = ['.access_log', '_ols.access_log', '-access_log', '.log'];

    /** Teto de leitura por arquivo: o trecho novo de poucos minutos e pequeno. */
    private const MAX_READ_BYTES = 33554432;

    /** Respostas do Cloudflare que nao passaram pela origem. */
    private const CF_CACHE_HITS = ['HIT', 'STALE', 'UPDATING', 'REVALIDATED'];

    /**
     * @param array<int,string> $patterns globs dos logs de acesso
     */
    public function __construct(
        private Logger $logger,
        private int $waitSeconds = 5,
        private int $retrySeconds = 10,
        private array $patterns = self::DEFAULT_PATTERNS
    ) {
        $this->waitSeconds  = max(0, min(60, $waitSeconds));
        $this->retrySeconds = max(0, min(120, $retrySeconds));
    }

    /**
     * Tamanho atual de cada log de acesso. Chamar ANTES das verificacoes.
     *
     * @return array<string,int> caminho => bytes
     */
    public function snapshot(): array
    {
        $sizes = [];

        foreach ($this->logFiles() as $file) {
            $size = @filesize($file);

            if ($size !== false) {
                $sizes[$file] = $size;
            }
        }

        return $sizes;
    }

    /**
     * Preenche `hosting` e `hosting_detail` em cada site e remove os campos
     * internos da verificacao, que nao vao ao painel.
     *
     * @param  array<int,array<string,mixed>> $sites    saida do HttpCheckService
     * @param  array<string,int>              $snapshot saida de snapshot()
     * @return array<int,array<string,mixed>>
     */
    public function verify(array $sites, array $snapshot): array
    {
        $pending = [];

        foreach ($sites as $site) {
            $token = (string) ($site['probe_token'] ?? '');

            if ($token !== '' && ($site['http_status'] ?? null) !== null) {
                $pending[$token] = true;
            }
        }

        $found = [];

        if ($pending !== []) {
            // Da tempo de o servidor web gravar as ultimas linhas.
            $this->pause($this->waitSeconds);
            $found = $this->search(array_keys($pending), $snapshot);

            // Segunda leitura so para quem ainda pode virar "elsewhere": uma
            // linha gravada com atraso nao pode gerar um aviso falso.
            $missing = array_diff(array_keys($pending), array_keys($found));

            if ($missing !== [] && $this->retrySeconds > 0) {
                $this->pause($this->retrySeconds);
                $found += $this->search(array_values($missing), $snapshot);
            }
        }

        $files  = $this->logFiles();
        $counts = [self::HERE => 0, self::ELSEWHERE => 0, self::UNKNOWN => 0];

        foreach ($sites as $index => $site) {
            [$hosting, $detail] = $this->classify($site, $found, $files);

            $sites[$index]['hosting']        = $hosting;
            $sites[$index]['hosting_detail'] = $detail;
            $counts[$hosting]++;

            unset(
                $sites[$index]['probe_token'],
                $sites[$index]['cf_cache_status'],
                $sites[$index]['cf_mitigated']
            );
        }

        $this->logger->info('Prova de entrega concluida.', [
            'aqui'           => $counts[self::HERE],
            'outro_servidor' => $counts[self::ELSEWHERE],
            'sem_conclusao'  => $counts[self::UNKNOWN],
        ]);

        return $sites;
    }

    /**
     * @param  array<string,mixed>  $site
     * @param  array<string,string> $found token => arquivo onde apareceu
     * @param  array<int,string>    $files
     * @return array{0:string,1:string}
     */
    private function classify(array $site, array $found, array $files): array
    {
        $token  = (string) ($site['probe_token'] ?? '');
        $status = $site['http_status'] ?? null;

        if ($token === '' || $status === null) {
            return [self::UNKNOWN, 'site sem resposta'];
        }

        if (isset($found[$token])) {
            return [self::HERE, 'visita registrada em ' . basename($found[$token])];
        }

        $mitigated = (string) ($site['cf_mitigated'] ?? '');

        if ($mitigated !== '') {
            return [self::UNKNOWN, 'Cloudflare barrou o agente (' . $mitigated . ')'];
        }

        $cache = strtoupper((string) ($site['cf_cache_status'] ?? ''));

        if (\in_array($cache, self::CF_CACHE_HITS, true)) {
            return [self::UNKNOWN, 'resposta veio do cache do Cloudflare'];
        }

        if ((int) $status >= 400) {
            return [self::UNKNOWN, sprintf('HTTP %d sem registro no log', (int) $status)];
        }

        if ($files === []) {
            return [self::UNKNOWN, 'nenhum log de acesso encontrado no servidor'];
        }

        if (!$this->hasOwnLog((string) $site['domain'], $files)) {
            return [self::UNKNOWN, 'log de acesso do site nao encontrado'];
        }

        return [self::ELSEWHERE, 'a visita nao chegou a este servidor'];
    }

    /**
     * Procura os codigos no trecho de cada log escrito depois do snapshot.
     *
     * @param  array<int,string> $tokens
     * @param  array<string,int> $snapshot
     * @return array<string,string> token => arquivo
     */
    private function search(array $tokens, array $snapshot): array
    {
        $found   = [];
        $pending = array_fill_keys($tokens, true);

        foreach ($this->logFiles() as $file) {
            if ($pending === []) {
                break;
            }

            $chunk = $this->readAppended($file, $snapshot[$file] ?? 0);

            if ($chunk === '' || !str_contains($chunk, HttpCheckService::PROBE_PREFIX)) {
                continue;
            }

            foreach (array_keys($pending) as $token) {
                if (str_contains($chunk, $token)) {
                    $found[$token] = $file;
                    unset($pending[$token]);
                }
            }
        }

        return $found;
    }

    /**
     * Le o que foi escrito no arquivo a partir de $offset.
     *
     * Arquivo menor que o snapshot foi rotacionado no meio do ciclo: o trecho
     * novo comeca do zero. Uma linha perdida na rotacao vira, no maximo, uma
     * verificacao "elsewhere" isolada - e o painel exige varias seguidas.
     */
    private function readAppended(string $file, int $offset): string
    {
        clearstatcache(true, $file);
        $size = @filesize($file);

        if ($size === false || $size === 0) {
            return '';
        }

        if ($size < $offset) {
            $offset = 0;
        }

        $length = min($size - $offset, self::MAX_READ_BYTES);

        if ($length <= 0) {
            return '';
        }

        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            if (fseek($handle, $offset) !== 0) {
                return '';
            }

            $data = fread($handle, $length);

            return \is_string($data) ? $data : '';
        } finally {
            fclose($handle);
        }
    }

    /** O dominio tem um log de acesso proprio entre os arquivos encontrados? */
    private function hasOwnLog(string $domain, array $files): bool
    {
        foreach ($files as $file) {
            $name = basename($file);

            foreach (self::OWN_LOG_SUFFIXES as $suffix) {
                if ($name === $domain . $suffix) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<int,string> */
    private function logFiles(): array
    {
        $files = [];

        foreach ($this->patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                // error_log do CyberPanel, .error.log do aaPanel: nao sao acesso.
                if (stripos(basename($file), 'error') !== false || !is_file($file)) {
                    continue;
                }

                $files[$file] = true;
            }
        }

        return array_keys($files);
    }

    private function pause(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }
}
