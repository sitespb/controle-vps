-- ---------------------------------------------------------------------------
-- site_checks.hosting_status - resultado da prova de entrega em cada coleta
--
-- O aviso "hospedado em outro servidor" so sai depois de N coletas SEGUIDAS
-- com `elsewhere` (monitoring.hosting.confirmations), como o de site offline.
-- Uma linha de log rotacionada no meio do ciclo nao pode virar cobranca
-- indevida ao cliente.
-- ---------------------------------------------------------------------------
ALTER TABLE `site_checks`
    ADD COLUMN `hosting_status` VARCHAR(10) NULL DEFAULT NULL COMMENT 'here, elsewhere ou unknown' AFTER `error`;
