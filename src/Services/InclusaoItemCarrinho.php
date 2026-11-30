<?php

namespace iEducar\Packages\BuritiAlmoxarifadoEscolar\Services;

use App\User;
use iEducar\Packages\BuritiAlmoxarifadoEscolar\Support\PermissoesAlmoxarifado;
use RuntimeException;

/**
 * Inclusão de item no carrinho com as mesmas regras da tela web:
 * catálogo com saldo, alerta sem saldo, ou fora do catálogo só com permissão.
 */
final class InclusaoItemCarrinho
{
    /**
     * @return list<array{id:int,sku:string,titulo:string,saldo:int,minimo:int,foto:?string,foto_url:?string}>
     */
    public static function catalogo(): array
    {
        if (PocRegistro::contar('item') > 0) {
            $out = [];
            foreach (PocRegistro::listar('item', 500) as $r) {
                $p = $r['payload'];
                $foto = trim((string) ($p['foto'] ?? ''));
                $foto = $foto !== '' ? $foto : null;
                $out[] = [
                    'id' => (int) $r['id'],
                    'sku' => (string) ($p['sku'] ?? $r['meta'] ?? 'SKU'.$r['id']),
                    'titulo' => (string) ($p['titulo'] ?? $r['titulo']),
                    'saldo' => (int) ($p['saldo'] ?? 0),
                    'minimo' => (int) ($p['minimo'] ?? 0),
                    'foto' => $foto,
                    'foto_url' => ItemFoto::url($foto),
                ];
            }

            return $out;
        }

        if (! (bool) config('almoxarifado.seed_demo_se_vazio', true)) {
            return [];
        }

        return [
            ['id' => 0, 'sku' => 'CAD-A4', 'titulo' => 'Caderno A4', 'saldo' => 120, 'minimo' => 40, 'foto' => null, 'foto_url' => null],
            ['id' => 0, 'sku' => 'LAP-HB', 'titulo' => 'Lápis HB', 'saldo' => 18, 'minimo' => 50, 'foto' => null, 'foto_url' => null],
            ['id' => 0, 'sku' => 'SULFITE', 'titulo' => 'Resma sulfite', 'saldo' => 64, 'minimo' => 20, 'foto' => null, 'foto_url' => null],
            ['id' => 0, 'sku' => 'GIZ', 'titulo' => 'Giz branco', 'saldo' => 8, 'minimo' => 30, 'foto' => null, 'foto_url' => null],
        ];
    }

    /**
     * @return array{mensagem:string}
     */
    public static function incluir(
        User $user,
        int $pedidoId,
        string $modo,
        string $item,
        int $quantidade,
        string $tituloLivre = '',
        string $skuLivre = '',
    ): array {
        $qtd = max(1, $quantidade);
        $pedido = PedidoCarrinho::obter($pedidoId);

        if ($modo === 'fora_catalogo') {
            if (! PermissoesAlmoxarifado::podePedidoForaCatalogo($user)) {
                throw new RuntimeException('Sem permissão para pedir item fora do catálogo. Libere «Pedido fora do catálogo» (cadastra) ou ALMOXARIFADO_PEDIDO_FORA_CATALOGO=true.');
            }
            $titulo = trim($tituloLivre !== '' ? $tituloLivre : $item);
            $skuLivre = strtoupper(trim($skuLivre));
            if ($titulo === '') {
                throw new RuntimeException('Descreva o item não cadastrado.');
            }
            foreach (self::catalogo() as $i) {
                if (strcasecmp($i['sku'], $titulo) === 0
                    || strcasecmp($i['titulo'], $titulo) === 0
                    || ($skuLivre !== '' && strcasecmp($i['sku'], $skuLivre) === 0)) {
                    throw new RuntimeException('Este item já existe no catálogo ('.$i['sku'].'). Use a lista de itens disponíveis.');
                }
            }
            $sku = $skuLivre !== '' ? $skuLivre : 'NOVO';
            $alertaId = AlertaCompra::registrar([
                'sku' => $sku,
                'titulo' => $titulo,
                'quantidade' => $qtd,
                'motivo' => 'fora_catalogo',
                'escola' => (string) ($pedido['payload']['escola'] ?? ''),
                'setor' => $pedido['payload']['setor'] ?? null,
                'pedido_id' => $pedidoId,
                'solicitante' => $pedido['payload']['solicitante'] ?? null,
                'solicitante_id' => $pedido['payload']['solicitante_id'] ?? null,
            ]);
            PedidoCarrinho::adicionarItem($pedidoId, $sku, $titulo, $qtd, 'fora_catalogo', $alertaId);

            return ['mensagem' => "{$qtd}× {$titulo} incluído (fora do catálogo). Alerta de compra #{$alertaId} gerado."];
        }

        [$sku, $titulo] = self::resolver($item);
        if ($sku === '' || $titulo === '') {
            throw new RuntimeException('Selecione um item do catálogo.');
        }

        $catalogo = null;
        foreach (self::catalogo() as $i) {
            if (strcasecmp($i['sku'], $sku) === 0) {
                $catalogo = $i;
                break;
            }
        }
        if ($catalogo === null) {
            if (! PermissoesAlmoxarifado::podePedidoForaCatalogo($user)) {
                throw new RuntimeException('Item não cadastrado. Só quem tem permissão especial pode pedir fora do catálogo.');
            }

            throw new RuntimeException('Item não encontrado no catálogo. Use «Item não cadastrado» com a permissão especial.');
        }

        $saldo = (int) ($catalogo['saldo'] ?? 0);
        if ($saldo <= 0) {
            if (! PermissoesAlmoxarifado::podePedidoForaCatalogo($user)) {
                throw new RuntimeException("Item «{$titulo}» sem saldo disponível. Sem permissão para gerar alerta de compra.");
            }
            $alertaId = AlertaCompra::registrar([
                'sku' => $sku,
                'titulo' => $titulo,
                'quantidade' => $qtd,
                'motivo' => 'sem_saldo',
                'escola' => (string) ($pedido['payload']['escola'] ?? ''),
                'setor' => $pedido['payload']['setor'] ?? null,
                'pedido_id' => $pedidoId,
                'solicitante' => $pedido['payload']['solicitante'] ?? null,
                'solicitante_id' => $pedido['payload']['solicitante_id'] ?? null,
            ]);
            PedidoCarrinho::adicionarItem(
                $pedidoId,
                $sku,
                $titulo,
                $qtd,
                'sem_saldo',
                $alertaId,
                isset($catalogo['foto']) ? (string) $catalogo['foto'] : null,
            );

            return ['mensagem' => "{$qtd}× {$titulo} sem saldo — alerta de compra #{$alertaId} gerado."];
        }

        if ($qtd > $saldo) {
            throw new RuntimeException("Saldo insuficiente de {$titulo}: disponível {$saldo}.");
        }

        PedidoCarrinho::adicionarItem(
            $pedidoId,
            $sku,
            $titulo,
            $qtd,
            'catalogo',
            null,
            isset($catalogo['foto']) ? (string) $catalogo['foto'] : null,
        );

        return ['mensagem' => "{$qtd}× {$titulo} no carrinho."];
    }

    /** @return array{0:string,1:string} */
    private static function resolver(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return ['', ''];
        }

        if (str_contains($raw, '·')) {
            [$sku, $titulo] = array_map('trim', explode('·', $raw, 2));

            return [strtoupper($sku), $titulo !== '' ? $titulo : $sku];
        }

        foreach (self::catalogo() as $i) {
            if (strcasecmp($i['sku'], $raw) === 0 || strcasecmp($i['titulo'], $raw) === 0) {
                return [$i['sku'], $i['titulo']];
            }
        }

        return [strtoupper($raw), $raw];
    }
}
