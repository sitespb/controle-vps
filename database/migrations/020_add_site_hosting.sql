-- ---------------------------------------------------------------------------
-- sites.hosting_status - a visita ao dominio chega a ESTE servidor?
--
-- O agente visita cada dominio com um codigo unico no User-Agent e depois
-- procura esse codigo no log de acesso do proprio servidor (prova de entrega,
-- agent/lib/HostingProbeService.php):
--
--   here       o codigo esta no log: o site e servido por este servidor
--   elsewhere  o site respondeu, mas o codigo nao chegou: outra hospedagem
--   unknown    nao deu para concluir (Cloudflare barrou, cache, sem log...)
--   NULL       agente anterior a v1.2.4, que nao faz a verificacao
--
-- `hosting_detail` guarda o motivo em texto, para a tela do site explicar o
-- "unknown" sem o operador precisar abrir o log do agente.
-- ---------------------------------------------------------------------------
ALTER TABLE `sites`
    ADD COLUMN `hosting_status` VARCHAR(10) NULL DEFAULT NULL COMMENT 'here, elsewhere ou unknown (prova de entrega)' AFTER `ip`,
    ADD COLUMN `hosting_detail` VARCHAR(120) NULL DEFAULT NULL COMMENT 'Motivo do resultado da prova de entrega' AFTER `hosting_status`;
