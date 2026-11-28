<?php

namespace iEducar\Packages\BuritiAlmoxarifadoEscolar\Services;

use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Autenticidade da nota (código único do documento) + de cada etapa assinado,
 * com envio ao LibreSign quando o módulo de assinatura digital estiver ativo.
 */
final class NotaAssinaturaDigital
{
    /** @var list<string> Assinaturas formais (sem Separação / Em trânsito). */
    private const ETAPAS = ['aceite', 'entrega', 'conferencia'];

    public function ativo(): bool
    {
        if (! class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\AssinaturaOrquestrador::class)) {
            return false;
        }

        try {
            return app(\iEducar\Packages\BuritiAssinaturaDigital\Services\AssinaturaOrquestrador::class)->disponivel();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Após gravar a etapa localmente: garante código do documento, código da assinatura
     * e (se possível) pedido LibreSign daquela etapa.
     *
     * @param  array<string,mixed>  $payload  payload já com a etapa assinada
     * @return array<string,mixed> payload enriquecido
     */
    public function aposAssinarEtapa(
        int $pedidoId,
        string $etapa,
        array $payload,
        string $responsavel,
        ?string $login = null,
    ): array {
        if (! in_array($etapa, self::ETAPAS, true)) {
            return $payload;
        }

        $payload = $this->garantirValidacaoDocumento($pedidoId, $payload);

        $assinatura = is_array($payload['assinaturas'][$etapa] ?? null)
            ? $payload['assinaturas'][$etapa]
            : [];

        if (trim((string) ($assinatura['codigo_validacao'] ?? '')) === '') {
            $reg = $this->registrarValidacao(
                'almox_assinatura_'.$etapa,
                [
                    'pedido_id' => $pedidoId,
                    'etapa' => $etapa,
                    'rotulo' => PedidoCarrinho::rotuloEtapa($etapa),
                    'responsavel' => $responsavel,
                    'login' => $login,
                    'escola' => (string) ($payload['escola'] ?? ''),
                    'documento_codigo' => (string) ($payload['validacao']['codigo'] ?? ''),
                    'quando' => (string) ($assinatura['quando_iso'] ?? now()->toIso8601String()),
                ],
            );
            if ($reg !== null) {
                $assinatura['codigo_validacao'] = $reg['codigo'];
                $assinatura['url_validacao'] = $reg['url'];
            }
        }

        if ($this->ativo() && empty($assinatura['pedido_assinatura_id'])) {
            // Web: responde rápido e envia ao LibreSign depois da resposta HTTP.
            // CLI/queue: sincroniza na hora.
            if ($this->adiarLibreSignNaWeb()) {
                $assinatura['status_libresign'] = 'agendado';
                $payload['assinaturas'][$etapa] = $assinatura;
                // Espelha já no pedido LS existente (Aceite/Entrega) para o card do painel
                // não depender do envio assíncrono (que pode falhar com 429).
                $this->espelharEtapaNoPedidoLibreSignExistente(
                    $pedidoId,
                    $etapa,
                    $assinatura,
                    $responsavel,
                    $login,
                );
                $this->agendarEnvioLibreSign($pedidoId, $etapa, $payload, $responsavel, $login);

                return $payload;
            }

            $ls = $this->enviarLibreSignEtapa($pedidoId, $etapa, $payload, $responsavel, $login);
            if ($ls !== null) {
                $assinatura = $this->aplicarResultadoLibreSign($assinatura, $ls, $payload, $etapa);
                $st = mb_strtolower(trim((string) ($assinatura['status_libresign'] ?? '')));
                // Só tenta de novo se o orquestrador não concluiu (evita 2× find/sign no LS).
                if (! in_array($st, ['assinado', 'completo', '3'], true)) {
                    $assinatura = $this->concluirLibreSignSePendente($assinatura);
                }
            } else {
                $assinatura['status_libresign'] = $assinatura['status_libresign'] ?? 'falhou_envio';
                $this->espelharEtapaNoPedidoLibreSignExistente(
                    $pedidoId,
                    $etapa,
                    $assinatura,
                    $responsavel,
                    $login,
                );
            }
        }

        $payload['assinaturas'][$etapa] = $assinatura;

        return $payload;
    }

    /**
     * Reparo leve (GET da nota): só códigos locais e URL do portal — sem HTTP ao LibreSign.
     * Reparo remoto (CLI / ?reparar=1): pode gerar PDF e sincronizar LS.
     *
     * @param  array<string,mixed>  $payload
     * @param  array{remoto?:bool}  $opcoes
     * @return array{payload:array<string,mixed>,alterado:bool}
     */
    public function repararSeNecessario(int $pedidoId, array $payload, array $opcoes = []): array
    {
        $antes = json_encode($payload);
        $payload = $this->garantirValidacaoDocumento($pedidoId, $payload);
        $remoto = ! empty($opcoes['remoto']);

        foreach (self::ETAPAS as $etapa) {
            $a = is_array($payload['assinaturas'][$etapa] ?? null) ? $payload['assinaturas'][$etapa] : null;
            if ($a === null || trim((string) ($a['responsavel'] ?? '')) === '') {
                continue;
            }

            // Sempre: URL portal no lugar de docker / path LibreSign.
            $a = $this->normalizarUrlPortalEtapa($a);

            $temCodigo = trim((string) ($a['codigo_validacao'] ?? '')) !== '';
            if (! $temCodigo) {
                $payload['assinaturas'][$etapa] = $a;
                $payload = $this->aposAssinarEtapa(
                    $pedidoId,
                    $etapa,
                    $payload,
                    (string) $a['responsavel'],
                    isset($a['login']) ? (string) $a['login'] : null,
                );
                // aposAssinarEtapa já agenda/envia LS; não sincroniza de novo no GET.
                continue;
            }

            if (! $remoto) {
                $payload['assinaturas'][$etapa] = $a;
                continue;
            }

            $temPedidoLs = ! empty($a['pedido_assinatura_id']);
            if (! $temPedidoLs) {
                $payload['assinaturas'][$etapa] = $a;
                $payload = $this->aposAssinarEtapa(
                    $pedidoId,
                    $etapa,
                    $payload,
                    (string) $a['responsavel'],
                    isset($a['login']) ? (string) $a['login'] : null,
                );
                $a = is_array($payload['assinaturas'][$etapa] ?? null) ? $payload['assinaturas'][$etapa] : $a;
            }

            $a = $this->sincronizarEtapaLibreSign($a, $etapa);
            $payload['assinaturas'][$etapa] = $a;
        }

        $alterado = json_encode($payload) !== $antes;

        return ['payload' => $payload, 'alterado' => $alterado];
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function garantirValidacaoDocumento(int $pedidoId, array $payload): array
    {
        $atual = is_array($payload['validacao'] ?? null) ? $payload['validacao'] : [];
        if (trim((string) ($atual['codigo'] ?? '')) !== '') {
            $payload['validacao'] = $atual;

            return $payload;
        }

        $reg = $this->registrarValidacao('almox_nota_pedido', [
            'pedido_id' => $pedidoId,
            'escola' => (string) ($payload['escola'] ?? ''),
            'setor' => (string) ($payload['setor'] ?? ''),
            'status' => (string) ($payload['status'] ?? ''),
            'itens' => count($payload['itens'] ?? []),
            'ver_url' => url('/almoxarifado-escolar/pedidos/'.$pedidoId.'/nota'),
        ]);

        if ($reg === null) {
            return $payload;
        }

        $payload['validacao'] = [
            'codigo' => $reg['codigo'],
            'url' => $reg['url'],
            'qr_data_uri' => $reg['qr_data_uri'] ?? null,
            'via' => $reg['via'] ?? null,
            'emitido_em' => now()->toDateTimeString(),
        ];

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>|null
     */

    /**
     * Signatários LibreSign = etapas concluídas até a atual (cada uma com conta técnica distinta).
     *
     * @param  array<string,mixed>  $payload
     * @return list<array<string,mixed>>
     */
    private function signatariosAcumuladosAteEtapa(
        array $payload,
        string $etapaAtual,
        string $responsavelAtual,
        ?string $loginAtual,
    ): array {
        $assin = is_array($payload['assinaturas'] ?? null) ? $payload['assinaturas'] : [];
        $contas = [];
        foreach ([1, 2, 3, 4] as $n) {
            $acc = trim((string) config('assinatura.libresign.signer'.$n, ''));
            if ($acc === '') {
                $acc = 'signer'.$n;
            }
            $pwd = trim((string) config('assinatura.libresign.signer'.$n.'_password', ''));
            if ($pwd === '') {
                $pwd = 'Signer'.$n.'-Dev!';
            }
            $contas[] = ['account' => $acc, 'password' => $pwd];
        }

        $posAtual = array_search($etapaAtual, self::ETAPAS, true);
        if ($posAtual === false) {
            $posAtual = count(self::ETAPAS) - 1;
        }

        $out = [];
        $idx = 0;
        $vistosAccount = [];
        foreach (self::ETAPAS as $pos => $etapa) {
            if ($pos > $posAtual) {
                break;
            }
            $cargo = PedidoCarrinho::rotuloEtapa($etapa);
            $a = is_array($assin[$etapa] ?? null) ? $assin[$etapa] : null;
            $ehAtual = $etapa === $etapaAtual;

            $nome = $ehAtual
                ? trim($responsavelAtual)
                : trim((string) ($a['responsavel'] ?? ''));
            if ($nome === '') {
                if (! $ehAtual) {
                    continue;
                }
                $nome = $cargo;
            }
            $login = $ehAtual
                ? $loginAtual
                : (isset($a['login']) ? (string) $a['login'] : null);
            $userId = $ehAtual
                ? (\Illuminate\Support\Facades\Auth::id() ? (int) \Illuminate\Support\Facades\Auth::id() : null)
                : (isset($a['responsavel_id']) ? (int) $a['responsavel_id'] : null);

            // Uma conta LibreSign por etapa (índice) — a validação LS lista todas as assinaturas.
            $slot = $contas[$idx % count($contas)];
            $account = $slot['account'];
            $password = $slot['password'];
            if (isset($vistosAccount[strtolower($account)])) {
                foreach ($contas as $c) {
                    if (! isset($vistosAccount[strtolower($c['account'])])) {
                        $account = $c['account'];
                        $password = $c['password'];
                        break;
                    }
                }
            }
            $vistosAccount[strtolower($account)] = true;

            $ident = $this->identificadorSignatario($login, $userId, $nome);
            $modulo = $this->rotuloModuloHumanizado();
            // LibreSign: matrícula/login + setor/módulo (etapa fica no nome do documento).
            $rotuloLs = $ident.' — '.$modulo;

            $out[] = array_filter([
                'nome' => $nome,
                'cargo' => $cargo,
                'displayName' => $rotuloLs,
                'description' => $rotuloLs,
                'login' => $login,
                'user_id' => $userId,
                'account' => $account,
                'password' => $password !== '' ? $password : null,
            ], static fn ($v) => $v !== null && $v !== '');

            $idx++;
        }

        if ($out === []) {
            $slot = $contas[0];
            $userId = \Illuminate\Support\Facades\Auth::id() ? (int) \Illuminate\Support\Facades\Auth::id() : null;
            $ident = $this->identificadorSignatario($loginAtual, $userId, $responsavelAtual);
            $rotuloLs = $ident.' — '.$this->rotuloModuloHumanizado();
            $out[] = array_filter([
                'nome' => $responsavelAtual,
                'cargo' => PedidoCarrinho::rotuloEtapa($etapaAtual),
                'displayName' => $rotuloLs,
                'description' => $rotuloLs,
                'login' => $loginAtual,
                'user_id' => $userId,
                'account' => $slot['account'],
                'password' => $slot['password'] !== '' ? $slot['password'] : null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return $out;
    }

    /** Matrícula funcional (portal) ou login do servidor. */
    private function identificadorSignatario(?string $login, ?int $userId, string $fallbackNome = ''): string
    {
        $login = $login !== null ? trim($login) : '';
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('portal.funcionario')) {
                $q = \Illuminate\Support\Facades\DB::table('portal.funcionario as f');
                if ($userId !== null && $userId > 0) {
                    $q->where('f.ref_cod_pessoa_fj', $userId);
                } elseif ($login !== '') {
                    $q->whereRaw('lower(f.matricula) = ?', [mb_strtolower($login)]);
                } else {
                    $q = null;
                }
                if ($q !== null) {
                    $mat = trim((string) ($q->value('f.matricula') ?? ''));
                    if ($mat !== '') {
                        return $mat;
                    }
                }
            }
        } catch (Throwable) {
            //
        }

        if ($login !== '') {
            return $login;
        }

        $nome = trim($fallbackNome);

        return $nome !== '' ? $nome : 'servidor';
    }

    private function rotuloModuloHumanizado(): string
    {
        return 'Almoxarifado escolar';
    }

    private function enviarLibreSignEtapa(
        int $pedidoId,
        string $etapa,
        array $payload,
        string $responsavel,
        ?string $login,
    ): ?array {
        if (! class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\AssinaturaOrquestrador::class)) {
            return null;
        }

        try {
            $pdf = $this->gerarPdfNota($pedidoId, $payload);
            if ($pdf === null || $pdf === '' || ! str_starts_with($pdf, '%PDF')) {
                return null;
            }

            $orch = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\AssinaturaOrquestrador::class);
            $cargo = PedidoCarrinho::rotuloEtapa($etapa);

            // LibreSign deve listar TODAS as etapas já assinadas (com quem assinou), não só a atual.
            $signers = $this->signatariosAcumuladosAteEtapa($payload, $etapa, $responsavel, $login);

            return $orch->tentarSolicitarDeDocumento(
                'Nota almoxarifado #'.$pedidoId.' — '.$cargo,
                $pdf,
                $signers,
                [
                    'modulo_origem' => 'almoxarifado-escolar',
                    'origem' => 'almox_nota_etapa',
                    'pedido_id' => $pedidoId,
                    'etapa' => $etapa,
                    'etapa_rotulo' => $cargo,
                    'status_documento' => $cargo,
                    'etapas_esperadas' => array_map(
                        static fn (string $e): string => PedidoCarrinho::rotuloEtapa($e),
                        self::ETAPAS,
                    ),
                    // Todas as etapas já confirmadas no almox — conclui no LS agora.
                    'assinar_imediatamente' => true,
                    'forcar_assinatura_imediata' => true,
                    'codigo_validacao_exportacao' => (string) ($payload['validacao']['codigo'] ?? ''),
                    'url_validacao_exportacao' => (string) ($payload['validacao']['url'] ?? ''),
                ],
                'almox-nota-'.$pedidoId.'.pdf',
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }


    /**
     * Regenera o PDF visual (declaração institucional) da etapa.
     *
     * @return array{ok:bool,pdf:?string,uuid:?string,pedido_assinatura_id:?int}
     */

    /**
     * @param  array<string,mixed>  $assinatura
     * @return array<string,mixed>
     */

    /**
     * Alinha status/URL da etapa com o pedido LibreSign (portal, não host.docker.internal).
     *
     * @param  array<string,mixed>  $assinatura
     * @return array<string,mixed>
     */
    /** @param  array<string,mixed>  $assinatura */
    private function normalizarUrlPortalEtapa(array $assinatura): array
    {
        $cod = trim((string) ($assinatura['codigo_validacao'] ?? ''));
        if ($cod === '' || ! class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)) {
            return $assinatura;
        }
        $portal = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)
            ->urlPublica($cod);
        $atual = trim((string) ($assinatura['url_validacao'] ?? ''));
        if ($portal !== '' && (
            $atual === ''
            || str_contains($atual, 'host.docker.internal')
            || str_contains($atual, '/apps/libresign/')
        )) {
            if ($atual !== '' && str_contains($atual, '/apps/libresign/')) {
                $assinatura['url_validacao_libresign'] = $atual;
            }
            $assinatura['url_validacao'] = $portal;
        }

        return $assinatura;
    }

    private function adiarLibreSignNaWeb(): bool
    {
        if (! function_exists('app') || ! app()->bound('request')) {
            return false;
        }
        try {
            return ! app()->runningInConsole();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Quando o LibreSign ainda não gerou pedido desta etapa (429/agendado),
     * acrescenta o slot assinado no pedido LS mais recente da mesma nota.
     * Assim o card do painel reconhece quem fez Conferência / Entrega.
     *
     * @param  array<string,mixed>  $assinatura
     */
    private function espelharEtapaNoPedidoLibreSignExistente(
        int $pedidoId,
        string $etapa,
        array $assinatura,
        string $responsavel,
        ?string $login,
    ): void {
        if (! class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\PedidoAssinaturaService::class)) {
            return;
        }

        try {
            $pedidoLsId = 0;
            $atual = PedidoCarrinho::obter($pedidoId);
            $p = is_array($atual['payload'] ?? null) ? $atual['payload'] : [];
            $assin = is_array($p['assinaturas'] ?? null) ? $p['assinaturas'] : [];
            foreach (array_reverse(self::ETAPAS) as $et) {
                if ($et === $etapa) {
                    continue;
                }
                $id = (int) ($assin[$et]['pedido_assinatura_id'] ?? 0);
                if ($id > 0) {
                    $pedidoLsId = $id;
                    break;
                }
            }
            if ($pedidoLsId <= 0) {
                $row = \Illuminate\Support\Facades\DB::table('assinatura_digital.pedido')
                    ->where('meta', 'ilike', '%"pedido_id":'.$pedidoId.'%')
                    ->orderByDesc('id')
                    ->first(['id']);
                $pedidoLsId = (int) ($row->id ?? 0);
            }
            if ($pedidoLsId <= 0) {
                return;
            }

            $pedidos = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\PedidoAssinaturaService::class);
            $pedido = $pedidos->obter($pedidoLsId);
            if ($pedido === []) {
                return;
            }
            $meta = is_array($pedido['meta'] ?? null) ? $pedido['meta'] : [];
            $visuais = is_array($meta['assinaturas_visuais'] ?? null) ? $meta['assinaturas_visuais'] : [];
            $cargo = PedidoCarrinho::rotuloEtapa($etapa);
            $uid = (int) ($assinatura['responsavel_id'] ?? 0);
            if ($uid <= 0 && \Illuminate\Support\Facades\Auth::id()) {
                $uid = (int) \Illuminate\Support\Facades\Auth::id();
            }
            $loginSlot = $login !== null && $login !== ''
                ? $login
                : (isset($assinatura['login']) ? (string) $assinatura['login'] : null);
            $quando = (string) ($assinatura['quando_raw'] ?? $assinatura['quando_iso'] ?? now()->toDateTimeString());

            $jaTem = false;
            foreach ($visuais as $i => $v) {
                if (! is_array($v)) {
                    continue;
                }
                $mesmoCargo = mb_strtolower(trim((string) ($v['cargo'] ?? ''))) === mb_strtolower($cargo);
                $mesmoUid = $uid > 0 && (int) ($v['user_id'] ?? 0) === $uid;
                $mesmoLogin = $loginSlot !== null
                    && mb_strtolower(trim((string) ($v['login'] ?? ''))) === mb_strtolower($loginSlot);
                if ($mesmoCargo || $mesmoUid || $mesmoLogin) {
                    $temLs = trim((string) ($assinatura['url_validacao_libresign'] ?? $visuais[$i]['url_validacao_libresign'] ?? '')) !== ''
                        || trim((string) ($assinatura['libresign_uuid'] ?? '')) !== '';
                    $visuais[$i]['signed'] = $temLs;
                    $visuais[$i]['status'] = $temLs
                        ? 'Assinado digitalmente'
                        : 'Registrado no i-Educar (LibreSign pendente)';
                    $visuais[$i]['quando'] = $quando;
                    if (! empty($assinatura['url_validacao_libresign'])) {
                        $visuais[$i]['url_validacao_libresign'] = $assinatura['url_validacao_libresign'];
                    }
                    $visuais[$i]['nome'] = $responsavel !== '' ? $responsavel : (string) ($v['nome'] ?? $cargo);
                    $visuais[$i]['cargo'] = $cargo;
                    if ($uid > 0) {
                        $visuais[$i]['user_id'] = $uid;
                    }
                    if ($loginSlot) {
                        $visuais[$i]['login'] = $loginSlot;
                    }
                    $jaTem = true;
                    break;
                }
            }
            if (! $jaTem) {
                $temLs = trim((string) ($assinatura['url_validacao_libresign'] ?? '')) !== ''
                    || trim((string) ($assinatura['libresign_uuid'] ?? '')) !== '';
                $visuais[] = array_filter([
                    'nome' => $responsavel !== '' ? $responsavel : $cargo,
                    'cargo' => $cargo,
                    'quando' => $quando,
                    'login' => $loginSlot,
                    'user_id' => $uid > 0 ? $uid : null,
                    'signed' => $temLs,
                    'status' => $temLs
                        ? 'Assinado digitalmente'
                        : 'Registrado no i-Educar (LibreSign pendente)',
                    'codigo_validacao' => $assinatura['codigo_validacao'] ?? null,
                    'url_validacao' => $assinatura['url_validacao'] ?? null,
                    'url_validacao_libresign' => $assinatura['url_validacao_libresign'] ?? null,
                ], static fn ($v) => $v !== null && $v !== '');
            }

            $meta['assinaturas_visuais'] = array_values($visuais);
            $meta['etapa'] = $etapa;
            $meta['etapa_rotulo'] = $cargo;
            $meta['pedido_id'] = $pedidoId;
            $meta['modulo_origem'] = 'almoxarifado-escolar';
            $meta['origem'] = 'almox_nota_etapa';
            $meta['forcar_assinatura_imediata'] = true;
            $meta['etapas_esperadas'] = array_map(
                static fn (string $e): string => PedidoCarrinho::rotuloEtapa($e),
                self::ETAPAS,
            );

            \Illuminate\Support\Facades\DB::table('assinatura_digital.pedido')
                ->where('id', $pedidoLsId)
                ->update([
                    'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function agendarEnvioLibreSign(
        int $pedidoId,
        string $etapa,
        array $payload,
        string $responsavel,
        ?string $login,
    ): void {
        $rodar = function () use ($pedidoId, $etapa, $payload, $responsavel, $login): void {
            try {
                $atual = PedidoCarrinho::obter($pedidoId);
                $p = is_array($atual['payload'] ?? null) ? $atual['payload'] : $payload;
                $assinatura = is_array($p['assinaturas'][$etapa] ?? null) ? $p['assinaturas'][$etapa] : [];
                if (! empty($assinatura['pedido_assinatura_id'])) {
                    return;
                }
                $ls = $this->enviarLibreSignEtapa($pedidoId, $etapa, $p, $responsavel, $login);
                if ($ls === null) {
                    $assinatura['status_libresign'] = 'falhou_envio';
                    $p['assinaturas'][$etapa] = $assinatura;
                    $this->espelharEtapaNoPedidoLibreSignExistente(
                        $pedidoId,
                        $etapa,
                        $assinatura,
                        $responsavel,
                        $login,
                    );
                    PocRegistro::atualizar(
                        $pedidoId,
                        $p,
                        (string) ($p['escola'] ?? ''),
                        (string) (($atual['meta'] ?? '') ?: ($p['status'] ?? 'nota')),
                    );

                    return;
                }
                $assinatura = $this->aplicarResultadoLibreSign($assinatura, $ls, $p, $etapa);
                $st = mb_strtolower(trim((string) ($assinatura['status_libresign'] ?? '')));
                if (! in_array($st, ['assinado', 'completo', '3'], true)) {
                    $assinatura = $this->concluirLibreSignSePendente($assinatura);
                }
                $p['assinaturas'][$etapa] = $assinatura;
                PocRegistro::atualizar(
                    $pedidoId,
                    $p,
                    (string) ($p['escola'] ?? ''),
                    (string) (($atual['meta'] ?? '') ?: ($p['status'] ?? 'nota')),
                );
            } catch (Throwable $e) {
                report($e);
                try {
                    $atual = PedidoCarrinho::obter($pedidoId);
                    $p = is_array($atual['payload'] ?? null) ? $atual['payload'] : $payload;
                    $assinatura = is_array($p['assinaturas'][$etapa] ?? null) ? $p['assinaturas'][$etapa] : [];
                    $assinatura['status_libresign'] = 'falhou_envio';
                    $p['assinaturas'][$etapa] = $assinatura;
                    $this->espelharEtapaNoPedidoLibreSignExistente(
                        $pedidoId,
                        $etapa,
                        $assinatura,
                        $responsavel,
                        $login,
                    );
                    PocRegistro::atualizar(
                        $pedidoId,
                        $p,
                        (string) ($p['escola'] ?? ''),
                        (string) (($atual['meta'] ?? '') ?: ($p['status'] ?? 'nota')),
                    );
                } catch (Throwable) {
                    //
                }
            }
        };

        try {
            if (function_exists('dispatch')) {
                dispatch($rodar)->afterResponse();

                return;
            }
        } catch (Throwable) {
            //
        }
        try {
            app()->terminating($rodar);
        } catch (Throwable) {
            $rodar();
        }
    }

    /**
     * @param  array<string,mixed>  $assinatura
     * @param  array<string,mixed>  $ls
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function aplicarResultadoLibreSign(array $assinatura, array $ls, array &$payload, ?string $etapa = null): array
    {
        $assinatura['pedido_assinatura_id'] = (int) ($ls['pedido']['id'] ?? 0) ?: null;
        $assinatura['libresign_uuid'] = $ls['pedido']['libresign_uuid'] ?? null;
        $assinatura['status_libresign'] = $ls['pedido']['status'] ?? 'aguardando';

        $cargo = $etapa !== null && $etapa !== ''
            ? PedidoCarrinho::rotuloEtapa($etapa)
            : trim((string) ($assinatura['cargo'] ?? ''));
        $visuais = is_array($ls['assinaturas_visuais'] ?? null) ? $ls['assinaturas_visuais'] : [];
        $visual = $this->visualPorCargo($visuais, $cargo);

        // Trilha: cada etapa tem UUID próprio — nunca herdar o da 1ª assinatura.
        $metaPedido = is_array($ls['pedido']['meta'] ?? null) ? $ls['pedido']['meta'] : [];
        $trilha = is_array($metaPedido['libresign_trilha'] ?? null) ? $metaPedido['libresign_trilha'] : [];
        $itemTrilha = $this->trilhaPorCargo($trilha, $cargo);
        if ($itemTrilha !== null) {
            if (! empty($itemTrilha['uuid'])) {
                $assinatura['libresign_uuid'] = $itemTrilha['uuid'];
            }
            if (! empty($itemTrilha['url'])) {
                $assinatura['url_validacao_libresign'] = $itemTrilha['url'];
            }
        }

        if (is_array($visual)) {
            if (! empty($visual['codigo_validacao'])) {
                $assinatura['codigo_validacao'] = $visual['codigo_validacao'];
            }
            $portal = trim((string) ($visual['url_validacao_portal'] ?? $visual['url_validacao'] ?? ''));
            if ($portal !== '' && ! str_contains($portal, '/apps/libresign/')) {
                $assinatura['url_validacao'] = $portal;
            }
            if (! empty($visual['url_validacao_libresign']) && empty($assinatura['url_validacao_libresign'])) {
                $assinatura['url_validacao_libresign'] = $visual['url_validacao_libresign'];
            }
        }
        if (! empty($ls['codigo_validacao']) && empty($payload['validacao']['codigo_libresign'])) {
            $payload['validacao']['codigo_libresign'] = $ls['codigo_validacao'];
            $payload['validacao']['url_libresign'] = $ls['url_validacao'] ?? null;
        }

        return $assinatura;
    }

    /**
     * @param  list<array<string,mixed>>  $visuais
     * @return array<string,mixed>|null
     */
    private function visualPorCargo(array $visuais, string $cargo): ?array
    {
        $cargo = mb_strtolower(trim($cargo));
        if ($cargo !== '') {
            foreach ($visuais as $v) {
                if (! is_array($v)) {
                    continue;
                }
                if (mb_strtolower(trim((string) ($v['cargo'] ?? ''))) === $cargo) {
                    return $v;
                }
            }
        }

        return is_array($visuais[0] ?? null) ? $visuais[0] : null;
    }

    /**
     * @param  list<array<string,mixed>>  $trilha
     * @return array<string,mixed>|null
     */
    private function trilhaPorCargo(array $trilha, string $cargo): ?array
    {
        $cargo = mb_strtolower(trim($cargo));
        if ($cargo === '') {
            return null;
        }
        foreach ($trilha as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (mb_strtolower(trim((string) ($item['cargo'] ?? ''))) === $cargo) {
                return $item;
            }
        }

        return null;
    }

    private function sincronizarEtapaLibreSign(array $assinatura, string $etapa): array
    {
        $pedidoId = (int) ($assinatura['pedido_assinatura_id'] ?? 0);
        $uuid = trim((string) ($assinatura['libresign_uuid'] ?? ''));
        $assinatura = $this->normalizarUrlPortalEtapa($assinatura);

        if ($pedidoId <= 0 || $uuid === '') {
            return $assinatura;
        }
        if (! class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\PedidoAssinaturaService::class)) {
            return $assinatura;
        }

        try {
            $pedidos = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\PedidoAssinaturaService::class);
            $statusAtual = mb_strtolower(trim((string) ($assinatura['status_libresign'] ?? '')));
            if (! in_array($statusAtual, ['assinado', 'completo', '3'], true)) {
                $assinatura['_etapa_rotulo'] = PedidoCarrinho::rotuloEtapa($etapa);
                $assinatura = $this->concluirLibreSignSePendente($assinatura);
                unset($assinatura['_etapa_rotulo']);
            }

            $pedido = $pedidos->obter($pedidoId);
            $st = mb_strtolower(trim((string) ($pedido['status'] ?? '')));
            if ($st !== '') {
                $assinatura['status_libresign'] = $st;
            }

            // Espelha portal/LS do visual da MESMA etapa (não o [0] da trilha).
            $meta = is_array($pedido['meta'] ?? null) ? $pedido['meta'] : [];
            $visuais = is_array($meta['assinaturas_visuais'] ?? null) ? $meta['assinaturas_visuais'] : [];
            $cargo = PedidoCarrinho::rotuloEtapa($etapa);
            $visual = $this->visualPorCargo($visuais, $cargo);
            $itemTrilha = $this->trilhaPorCargo(
                is_array($meta['libresign_trilha'] ?? null) ? $meta['libresign_trilha'] : [],
                $cargo,
            );
            if ($itemTrilha !== null) {
                if (! empty($itemTrilha['uuid'])) {
                    $assinatura['libresign_uuid'] = $itemTrilha['uuid'];
                }
                if (! empty($itemTrilha['url'])) {
                    $assinatura['url_validacao_libresign'] = $itemTrilha['url'];
                }
            }
            if (is_array($visual)) {
                $portalVisual = trim((string) ($visual['url_validacao_portal'] ?? ''));
                if ($portalVisual !== '' && ! str_contains($portalVisual, '/apps/libresign/')) {
                    $assinatura['url_validacao'] = $portalVisual;
                }
                if (! empty($visual['url_validacao_libresign']) && empty($assinatura['url_validacao_libresign'])) {
                    $assinatura['url_validacao_libresign'] = $visual['url_validacao_libresign'];
                } elseif (
                    empty($assinatura['url_validacao_libresign'])
                    && ! empty($visual['url_validacao'])
                    && str_contains((string) $visual['url_validacao'], '/apps/libresign/')
                ) {
                    $assinatura['url_validacao_libresign'] = $visual['url_validacao'];
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $assinatura;
    }

    private function concluirLibreSignSePendente(array $assinatura): array
    {
        $status = (string) ($assinatura['status_libresign'] ?? '');
        $uuid = trim((string) ($assinatura['libresign_uuid'] ?? ''));
        $pedidoId = (int) ($assinatura['pedido_assinatura_id'] ?? 0);
        if ($uuid === '' || in_array($status, ['assinado', 'completo', '3'], true)) {
            return $assinatura;
        }
        if (! class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\PedidoAssinaturaService::class)) {
            return $assinatura;
        }

        try {
            $pedidos = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\PedidoAssinaturaService::class);
            $pedido = $pedidoId > 0 ? $pedidos->obter($pedidoId) : [];
            $signatarios = is_array($pedido['signatarios'] ?? null) ? $pedido['signatarios'] : [];
            $account = '';
            $password = '';
            foreach ($signatarios as $s) {
                if (! is_array($s)) {
                    continue;
                }
                $account = trim((string) ($s['account'] ?? ''));
                $password = trim((string) ($s['password'] ?? ''));
                if ($account !== '') {
                    break;
                }
            }
            if ($account === '' && class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\UsuarioLibreSign::class)) {
                $usuarios = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\UsuarioLibreSign::class);
                $cred = $usuarios->credenciaisParaAssinar([
                    'login' => $assinatura['login'] ?? null,
                    'user_id' => $assinatura['responsavel_id'] ?? null,
                    'cargo' => $assinatura['cargo'] ?? $assinatura['_etapa_rotulo'] ?? 'Separação',
                    'nome' => $assinatura['responsavel'] ?? null,
                ], null);
                $account = trim((string) ($cred['account'] ?? ''));
                $password = trim((string) ($cred['password'] ?? ''));
            }
            if ($account === '') {
                return $assinatura;
            }
            if ($password === '' && class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\UsuarioLibreSign::class)) {
                $password = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\UsuarioLibreSign::class)->senhaDaConta($account);
            }

            $res = $pedidos->assinarUm($uuid, $account, $password, $account);
            if ($pedidoId > 0) {
                $pedidos->sincronizarAposAssinatura($pedidoId, $uuid);
                $pedido = $pedidos->obter($pedidoId);
                $assinatura['status_libresign'] = (string) ($pedido['status'] ?? ($res['ok'] ?? false ? 'assinado' : $status));
            } elseif (! empty($res['ok'])) {
                $assinatura['status_libresign'] = 'assinado';
            }

            // Portal sob a assinatura (código individual).
            $cod = trim((string) ($assinatura['codigo_validacao'] ?? ''));
            if ($cod !== '' && class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)) {
                $assinatura['url_validacao'] = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)
                    ->urlPublica($cod);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $assinatura;
    }

    /**
     * Gera o PDF institucional da nota (sem tocar no LibreSign).
     * Usado na pré-visualização /assinatura-digital/pedidos/{id}/ver|pdf.
     */
    public function pdfInstitucional(int $pedidoId): ?string
    {
        try {
            $pedido = PedidoCarrinho::obter($pedidoId);
        } catch (Throwable) {
            return null;
        }

        $payload = is_array($pedido['payload'] ?? null) ? $pedido['payload'] : [];
        $pdf = $this->gerarPdfNota($pedidoId, $payload);
        if ($pdf === null || $pdf === '' || ! str_starts_with($pdf, '%PDF') || str_contains($pdf, 'BT /F1 10 Tf')) {
            return null;
        }

        return $pdf;
    }

    public function regenerarPdfLibreSign(int $pedidoId, string $etapa): array
    {
        $vazio = ['ok' => false, 'pdf' => null, 'uuid' => null, 'pedido_assinatura_id' => null];
        if (! in_array($etapa, self::ETAPAS, true)) {
            return $vazio;
        }

        try {
            $pedido = PedidoCarrinho::obter($pedidoId);
        } catch (Throwable) {
            return $vazio;
        }

        $payload = is_array($pedido['payload'] ?? null) ? $pedido['payload'] : [];
        $assinatura = is_array($payload['assinaturas'][$etapa] ?? null) ? $payload['assinaturas'][$etapa] : [];
        $uuidAntigo = trim((string) ($assinatura['libresign_uuid'] ?? ''));
        $pedidoAssinaturaId = (int) ($assinatura['pedido_assinatura_id'] ?? 0);

        $pdf = $this->gerarPdfNota($pedidoId, $payload);
        if ($pdf === null || $pdf === '' || ! str_starts_with($pdf, '%PDF') || str_contains($pdf, 'BT /F1 10 Tf')) {
            return $vazio;
        }

        if (class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\LibreSign\LibreSignClient::class) && $uuidAntigo !== '') {
            try {
                $ok = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\LibreSign\LibreSignClient::class)
                    ->substituirPdf($uuidAntigo, $pdf, 'almox-nota-'.$pedidoId.'-'.$etapa.'.pdf');
                if ($ok) {
                    return [
                        'ok' => true,
                        'pdf' => $pdf,
                        'uuid' => $uuidAntigo,
                        'pedido_assinatura_id' => $pedidoAssinaturaId > 0 ? $pedidoAssinaturaId : null,
                    ];
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Sempre devolve o PDF visual mesmo se o LibreSign não aceitar substituição.
        if (! class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\AssinaturaOrquestrador::class)) {
            return [
                'ok' => true,
                'pdf' => $pdf,
                'uuid' => $uuidAntigo !== '' ? $uuidAntigo : null,
                'pedido_assinatura_id' => $pedidoAssinaturaId > 0 ? $pedidoAssinaturaId : null,
            ];
        }

        try {
            $responsavel = (string) ($assinatura['responsavel'] ?? 'sistema');
            $login = isset($assinatura['login']) ? (string) $assinatura['login'] : null;
            $signers = $this->signatariosAcumuladosAteEtapa($payload, $etapa, $responsavel, $login);

            $ls = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\AssinaturaOrquestrador::class)
                ->tentarSolicitarDeDocumento(
                    'Nota almoxarifado #'.$pedidoId,
                    $pdf,
                    $signers,
                    [
                        'modulo_origem' => 'almoxarifado-escolar',
                        'origem' => 'almox_nota_etapa',
                        'pedido_id' => $pedidoId,
                        'etapa' => $etapa,
                        'etapas_esperadas' => array_map(
                            static fn (string $e): string => PedidoCarrinho::rotuloEtapa($e),
                            self::ETAPAS,
                        ),
                        'assinar_imediatamente' => true,
                        'forcar_assinatura_imediata' => true,
                        'codigo_validacao_exportacao' => (string) ($payload['validacao']['codigo'] ?? ''),
                        'url_validacao_exportacao' => (string) ($payload['validacao']['url'] ?? ''),
                    ],
                    'almox-nota-'.$pedidoId.'.pdf',
                );

            $novoUuid = (string) ($ls['pedido']['libresign_uuid'] ?? '');
            $novoId = (int) ($ls['pedido']['id'] ?? 0);
            if ($ls === null || $novoUuid === '') {
                return [
                    'ok' => true,
                    'pdf' => $pdf,
                    'uuid' => null,
                    'pedido_assinatura_id' => $pedidoAssinaturaId > 0 ? $pedidoAssinaturaId : null,
                ];
            }

            $assinatura['libresign_uuid'] = $novoUuid;
            $assinatura['status_libresign'] = $ls['pedido']['status'] ?? 'aguardando';
            if ($pedidoAssinaturaId > 0) {
                $assinatura['pedido_assinatura_id'] = $pedidoAssinaturaId;
            } elseif ($novoId > 0) {
                $assinatura['pedido_assinatura_id'] = $novoId;
            }
            $payload['assinaturas'][$etapa] = $assinatura;
            PocRegistro::atualizar($pedidoId, $payload);

            if ($pedidoAssinaturaId > 0) {
                \Illuminate\Support\Facades\DB::table('assinatura_digital.pedido')
                    ->where('id', $pedidoAssinaturaId)
                    ->update([
                        'libresign_uuid' => $novoUuid,
                        'libresign_file_id' => $ls['pedido']['libresign_file_id'] ?? null,
                        'status' => 'aguardando',
                        'status_libresign' => $ls['pedido']['status_libresign'] ?? ($ls['pedido']['status'] ?? null),
                        'updated_at' => now(),
                    ]);
                if ($novoId > 0 && $novoId !== $pedidoAssinaturaId) {
                    \Illuminate\Support\Facades\DB::table('assinatura_digital.pedido')
                        ->where('id', $novoId)
                        ->update([
                            'status' => 'cancelado',
                            'updated_at' => now(),
                        ]);
                }
            }

            return [
                'ok' => true,
                'pdf' => $pdf,
                'uuid' => $novoUuid,
                'pedido_assinatura_id' => $pedidoAssinaturaId > 0 ? $pedidoAssinaturaId : ($novoId ?: null),
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'ok' => true,
                'pdf' => $pdf,
                'uuid' => null,
                'pedido_assinatura_id' => $pedidoAssinaturaId > 0 ? $pedidoAssinaturaId : null,
            ];
        }
    }
    /**
     * @param  array<string,mixed>  $payload
     */
    /**
     * Quatro blocos de assinatura da nota (mesmo contrato visual da tela/PDF do almox).
     *
     * @return list<array{
     *   nome:string,
     *   cargo:string,
     *   quando:?string,
     *   status:string,
     *   codigo_validacao:?string,
     *   url_validacao:?string,
     *   etapa:string,
     *   concluida:bool,
     *   pedido_assinatura_id:?int
     * }>
     */
    public function assinantesParaExibicao(int $pedidoAlmoxId): array
    {
        try {
            $pedido = PedidoCarrinho::obter($pedidoAlmoxId);
        } catch (Throwable) {
            return [];
        }

        $payload = is_array($pedido['payload'] ?? null) ? $pedido['payload'] : [];
        $assin = is_array($payload['assinaturas'] ?? null) ? $payload['assinaturas'] : [];
        $out = [];

        foreach (self::ETAPAS as $etapa) {
            $a = is_array($assin[$etapa] ?? null) ? $assin[$etapa] : null;
            $concluida = $a !== null && trim((string) ($a['responsavel'] ?? '')) !== '';
            $cod = $concluida ? trim((string) ($a['codigo_validacao'] ?? '')) : '';
            $url = $concluida ? trim((string) ($a['url_validacao'] ?? '')) : '';
            if ($cod !== '' && (
                $url === ''
                || str_contains($url, 'host.docker.internal')
                || str_contains($url, '/apps/libresign/')
            )) {
                $url = class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)
                    ? app(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)->urlPublica($cod)
                    : url('/assinatura-digital/verificar/'.$cod);
            }

            $pedidoLs = $concluida ? (int) ($a['pedido_assinatura_id'] ?? 0) : 0;
            $statusLs = $concluida ? mb_strtolower(trim((string) ($a['status_libresign'] ?? ''))) : '';
            if ($concluida) {
                $status = in_array($statusLs, ['assinado', 'completo', '3'], true) || $pedidoLs > 0
                    ? 'Assinatura digital registrada'
                    : 'Assinado';
            } else {
                $status = 'Aguardando assinatura';
            }

            $out[] = [
                'nome' => $concluida ? (string) ($a['responsavel'] ?? '') : '',
                'cargo' => PedidoCarrinho::rotuloEtapa($etapa),
                'quando' => $concluida ? $this->formatarQuandoExibicao($a['quando'] ?? null) : null,
                'status' => $status,
                'codigo_validacao' => $cod !== '' ? $cod : null,
                'url_validacao' => $url !== '' ? $url : null,
                'etapa' => $etapa,
                'concluida' => $concluida,
                'pedido_assinatura_id' => $pedidoLs > 0 ? $pedidoLs : null,
            ];
        }

        return $out;
    }

    private function formatarQuandoExibicao(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (class_exists(\iEducar\Packages\BuritiLagunaAmbiente\Support\DataHora::class)) {
            return \iEducar\Packages\BuritiLagunaAmbiente\Support\DataHora::formatar($valor, false);
        }
        try {
            return \Carbon\Carbon::parse((string) $valor)
                ->timezone(config('app.timezone', 'America/Sao_Paulo'))
                ->format('d/m/Y H:i');
        } catch (Throwable) {
            return (string) $valor;
        }
    }

    /**
     * PDF institucional alinhado ao export `/almoxarifado-escolar/pedidos/{id}/nota/pdf`
     * (4 slots de assinatura, itens não atendidos, subtítulo completo).
     *
     * @param  array<string,mixed>  $payload
     */
    private function gerarPdfNota(int $pedidoId, array $payload): ?string
    {
        if (! class_exists(\iEducar\Packages\BuritiExportacaoUnificada\Services\EmissorDocumento::class)) {
            return null;
        }

        $status = PedidoCarrinho::normalizarStatus((string) ($payload['status'] ?? PedidoCarrinho::STATUS_SOLICITADO));
        $escola = (string) ($payload['escola'] ?? '—');
        $cabecalhos = ['#', 'SKU', 'Item', 'Qtd', 'Situação'];
        $linhas = [];
        foreach (array_values($payload['itens'] ?? []) as $i => $item) {
            $origem = (string) ($item['origem'] ?? 'catalogo');
            $linhas[] = [
                (string) ($i + 1),
                (string) ($item['sku'] ?? ''),
                (string) ($item['titulo'] ?? ''),
                (string) ($item['quantidade'] ?? 1),
                in_array($origem, ['sem_saldo', 'fora_catalogo'], true) ? 'Faltoso' : 'Atendido',
            ];
        }
        foreach (array_values($payload['itens_nao_atendidos'] ?? []) as $i => $item) {
            $linhas[] = [
                'N'.($i + 1),
                (string) ($item['sku'] ?? ''),
                (string) ($item['titulo'] ?? ''),
                (string) ($item['quantidade'] ?? 1),
                'Não atendido',
            ];
        }

        $assinaturas = [];
        foreach (self::ETAPAS as $et) {
            $a = is_array($payload['assinaturas'][$et] ?? null) ? $payload['assinaturas'][$et] : null;
            if ($a === null || trim((string) ($a['responsavel'] ?? '')) === '') {
                $assinaturas[] = [
                    'cargo' => PedidoCarrinho::rotuloEtapa($et),
                    'nome' => '',
                    'quando' => null,
                ];
                continue;
            }
            $assinaturas[] = [
                'cargo' => PedidoCarrinho::rotuloEtapa($et),
                'nome' => (string) $a['responsavel'],
                'quando' => $this->formatarQuandoExibicao($a['quando'] ?? null),
                'codigo_validacao' => $a['codigo_validacao'] ?? null,
                'url_validacao' => $a['url_validacao'] ?? null,
                'status' => ! empty($a['pedido_assinatura_id']) ? 'Assinatura digital registrada' : null,
            ];
        }

        $solicitante = trim((string) ($payload['solicitante'] ?? ''));
        $quandoSolicBruto = $payload['solicitado_em']
            ?? $payload['fechado_em']
            ?? ($payload['assinaturas']['aceite']['quando_raw'] ?? null)
            ?? ($payload['assinaturas']['aceite']['quando'] ?? null);
        if (($quandoSolicBruto === null || $quandoSolicBruto === '') && class_exists(PocRegistro::class)) {
            try {
                $quandoSolicBruto = PedidoCarrinho::obter($pedidoId)['created_at'] ?? null;
            } catch (Throwable) {
                $quandoSolicBruto = null;
            }
        }
        $quandoSolic = $this->formatarQuandoExibicao($quandoSolicBruto);
        $subtitulo = 'Pedido #'.$pedidoId
            .' · Escola: '.$escola
            .' · Status: '.PedidoCarrinho::rotuloStatus($status, $payload);
        if ($solicitante !== '') {
            $subtitulo .= "\nSolicitado por ".$solicitante
                .($quandoSolic !== '' && $quandoSolic !== '—' ? ' · '.$quandoSolic : '');
        } elseif (! empty($payload['fechado_em'])) {
            $subtitulo .= ' · Fechado em '.$this->formatarQuandoExibicao($payload['fechado_em']);
        }

        $tabela = new \iEducar\Packages\BuritiExportacaoUnificada\Support\TabelaExportacao(
            'Nota de material — Almoxarifado',
            $cabecalhos,
            $linhas,
            $subtitulo,
        );

        $validacao = is_array($payload['validacao'] ?? null) ? $payload['validacao'] : [];
        $codigoDoc = trim((string) ($validacao['codigo'] ?? ''));
        $urlDoc = trim((string) ($validacao['url'] ?? ''));
        if ($urlDoc === '' && $codigoDoc !== ''
            && class_exists(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)
        ) {
            $urlDoc = app(\iEducar\Packages\BuritiAssinaturaDigital\Services\ValidacaoPublicaService::class)
                ->urlPublica($codigoDoc);
        }
        $qrDoc = $validacao['qr_data_uri'] ?? null;
        $validacaoExistente = ($codigoDoc !== '' && $urlDoc !== '')
            ? [
                'codigo' => $codigoDoc,
                'url' => $urlDoc,
                'qr_data_uri' => is_string($qrDoc) ? $qrDoc : null,
            ]
            : null;

        $prev = Config::get('exportacao.assinatura_digital.habilitado');
        Config::set('exportacao.assinatura_digital.habilitado', false);
        try {
            // Código do documento já registrado em garantirValidacaoDocumento — reutiliza no rodapé/QR.
            $emitidoPor = '';
            foreach (array_reverse($assinaturas) as $slot) {
                if (trim((string) ($slot['nome'] ?? '')) !== '') {
                    $emitidoPor = (string) $slot['nome'];
                    break;
                }
            }
            $arquivo = app(\iEducar\Packages\BuritiExportacaoUnificada\Services\EmissorDocumento::class)->emitir(
                $tabela,
                \iEducar\Packages\BuritiExportacaoUnificada\Support\Formato::Pdf,
                'almoxarifado-escolar',
                $emitidoPor !== '' ? $emitidoPor : 'sistema',
                false,
                $assinaturas,
                'almox-nota-'.$pedidoId,
                $validacaoExistente,
            );

            return $arquivo->conteudo;
        } catch (Throwable $e) {
            report($e);

            return null;
        } finally {
            Config::set('exportacao.assinatura_digital.habilitado', $prev);
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{codigo:string,url:string,qr_data_uri:?string,via?:string}|null
     */
    private function registrarValidacao(string $tipo, array $payload): ?array
    {
        if (! class_exists(\iEducar\Packages\BuritiExportacaoUnificada\Services\ValidadorDocumentoBridge::class)) {
            return null;
        }

        try {
            $bridge = app(\iEducar\Packages\BuritiExportacaoUnificada\Services\ValidadorDocumentoBridge::class);
            if (! $bridge->habilitado()) {
                return null;
            }
            $reg = $bridge->registrar($tipo, $payload);
            if (($reg['codigo'] ?? '') === '') {
                return null;
            }

            return [
                'codigo' => (string) $reg['codigo'],
                'url' => (string) $reg['url'],
                'qr_data_uri' => $reg['qr_data_uri'] ?? null,
                'via' => (string) ($reg['via'] ?? ''),
            ];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
