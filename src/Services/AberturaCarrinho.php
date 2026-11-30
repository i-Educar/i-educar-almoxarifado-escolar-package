<?php

namespace iEducar\Packages\BuritiAlmoxarifadoEscolar\Services;

use App\Models\LegacyUserType;
use App\User;
use iEducar\Packages\BuritiAlmoxarifadoEscolar\Support\PermissoesAlmoxarifado;
use iEducar\Packages\BuritiAlmoxarifadoEscolar\Support\Processos;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Abertura de carrinho com as mesmas listas e regras da tela web:
 * escola da rede, setor configurado e solicitante vinculado à unidade.
 */
final class AberturaCarrinho
{
    /**
     * @return array{
     *     pode_abrir:bool,
     *     mensagem:?string,
     *     escolas:list<array{cod:int|null,nome:string}>,
     *     setores:list<string>,
     *     solicitantes:list<array{id:int,nome:string,login:string,escolas:list<int>}>,
     *     usuario:array{id:int|null,nome:string,pode_sem_vinculo:bool,escolas:list<int>}
     * }
     */
    public static function formulario(?User $user = null): array
    {
        $user ??= PermissoesAlmoxarifado::usuarioAtual();
        $pode = PermissoesAlmoxarifado::podeCarrinhoSetor($user);
        $dados = self::dadosUsuario($user);
        $id = $dados['id'];

        return [
            'pode_abrir' => $pode,
            'mensagem' => $pode ? null : 'Sem permissão para abrir carrinho por setor. Peça liberação do processo «Carrinho por setor» (cadastra) ou ALMOXARIFADO_CARRINHO_SETOR=true.',
            'escolas' => self::escolas(),
            'setores' => self::setores(),
            'solicitantes' => array_map(static function (array $u): array {
                return [
                    'id' => (int) $u['id'],
                    'nome' => (string) $u['nome'],
                    'login' => (string) ($u['login'] ?? ''),
                    'escolas' => self::codigosEscola((string) ($u['data']['escolas'] ?? '')),
                ];
            }, self::solicitantes($user)),
            'usuario' => [
                'id' => $id,
                'nome' => $dados['nome'],
                'pode_sem_vinculo' => self::podeSolicitarSemVinculo($user),
                'escolas' => $id !== null ? self::codigosDoUsuario($id) : [],
            ],
        ];
    }

    /**
     * @return array{id:int,payload:array<string,mixed>}
     */
    public static function abrir(?User $user, string $escola, string $setor, int $solicitanteId = 0): array
    {
        if (! PermissoesAlmoxarifado::podeCarrinhoSetor($user)) {
            throw new RuntimeException('Sem permissão para abrir carrinho por setor. Peça liberação do processo «Carrinho por setor» (cadastra) ou ALMOXARIFADO_CARRINHO_SETOR=true.');
        }

        $setor = trim($setor);
        if ($setor === '') {
            throw new RuntimeException('Informe o setor solicitante.');
        }
        if (! in_array($setor, self::setores(), true)) {
            throw new RuntimeException('Escolha um setor da lista.');
        }

        $escola = trim($escola);
        if ($escola === '') {
            throw new RuntimeException('Informe a escola / unidade.');
        }

        $escolhida = null;
        foreach (self::escolas() as $item) {
            if ((string) $item['nome'] === $escola) {
                $escolhida = $item;
                break;
            }
        }
        if ($escolhida === null) {
            throw new RuntimeException('Escolha uma escola da lista.');
        }

        $cod = isset($escolhida['cod']) && $escolhida['cod'] !== null ? (int) $escolhida['cod'] : null;
        if ($solicitanteId > 0) {
            $pessoa = self::solicitanteDaEscola($solicitanteId, $cod, $escola, $user);
            if ($pessoa === null) {
                throw new RuntimeException('O solicitante não está vinculado à escola selecionada. Escolha alguém da unidade.');
            }
            $solicitante = (string) $pessoa['nome'];
        } else {
            $dados = self::dadosUsuario($user);
            $solicitanteId = (int) ($dados['id'] ?? 0);
            $solicitante = $dados['nome'];
            if ($solicitanteId > 0 && ! self::pertenceEscola($solicitanteId, $escola)
                && ! self::podeSolicitarSemVinculo($user)) {
                throw new RuntimeException('Selecione um solicitante vinculado à escola «'.$escola.'».');
            }
        }

        return PedidoCarrinho::abrir(
            $escola,
            $solicitante,
            $solicitanteId > 0 ? $solicitanteId : null,
            $setor,
        );
    }

    /**
     * @return list<string>
     */
    public static function setores(): array
    {
        return array_values(array_filter(array_map(
            static fn ($setor): string => trim((string) $setor),
            (array) config('almoxarifado.setores', [])
        ), static fn (string $setor): bool => $setor !== ''));
    }

    /**
     * @return list<array{cod:int|null,nome:string}>
     */
    public static function escolas(): array
    {
        if (! (bool) config('almoxarifado.escolas_do_nucleo', true)) {
            return [['cod' => null, 'nome' => 'EMEF Norte'], ['cod' => null, 'nome' => 'EMEF Sul']];
        }
        if (! Schema::hasTable('pmieducar.escola') || ! Schema::hasTable('cadastro.juridica')) {
            return [['cod' => null, 'nome' => 'EMEF Norte'], ['cod' => null, 'nome' => 'EMEF Sul']];
        }
        try {
            return DB::table('pmieducar.escola')
                ->join('cadastro.juridica', 'cadastro.juridica.idpes', '=', 'pmieducar.escola.ref_idpes')
                ->where('pmieducar.escola.ativo', 1)
                ->orderBy('cadastro.juridica.fantasia')
                ->limit(200)
                ->get(['pmieducar.escola.cod_escola as cod', 'cadastro.juridica.fantasia as nome'])
                ->map(static fn ($r): array => ['cod' => (int) $r->cod, 'nome' => (string) $r->nome])
                ->all();
        } catch (Throwable) {
            return [['cod' => null, 'nome' => 'EMEF Norte']];
        }
    }

    public static function nomePorId(int $id, ?User $ator = null): ?string
    {
        if ($id < 1) {
            return null;
        }
        foreach (self::usuarios(null, $ator) as $u) {
            if ((int) $u['id'] === $id) {
                return (string) $u['nome'];
            }
        }

        try {
            if (Schema::hasTable('cadastro.pessoa')) {
                $nome = DB::table('cadastro.pessoa')->where('idpes', $id)->value('nome');
                if (is_string($nome) && trim($nome) !== '') {
                    return trim($nome);
                }
            }
        } catch (Throwable) {
            //
        }

        return null;
    }

    /**
     * @param  list<int>|null  $processos
     * @return list<array{id:int,nome:string,login:string,meta?:string,data:array{escolas:string}}>
     */
    public static function solicitantes(?User $ator = null): array
    {
        $lista = self::usuarios([
            Processos::CARRINHO_SETOR,
            Processos::PEDIDOS,
        ], $ator);

        return array_values(array_filter(
            $lista,
            static fn (array $u): bool => trim((string) ($u['data']['escolas'] ?? '')) !== ''
        ));
    }

    /**
     * @param  list<int>|null  $processos
     * @return list<array{id:int,nome:string,login:string,meta?:string,data:array{escolas:string}}>
     */
    public static function usuarios(?array $processos = null, ?User $ator = null): array
    {
        $processos ??= [
            Processos::PEDIDOS,
            Processos::MOVIMENTOS,
            Processos::PAINEL,
        ];
        $ator ??= PermissoesAlmoxarifado::usuarioAtual() ?? (Auth::user() instanceof User ? Auth::user() : null);

        if (class_exists(\iEducar\Packages\BuritiLagunaAmbiente\Support\UsuariosSelecionaveis::class)) {
            return self::comEscolas(\iEducar\Packages\BuritiLagunaAmbiente\Support\UsuariosSelecionaveis::paraSelect(
                $ator,
                $processos,
            ));
        }

        if (! Schema::hasTable('pmieducar.usuario') || ! Schema::hasTable('portal.funcionario')) {
            return [];
        }

        try {
            $rows = DB::table('pmieducar.usuario as u')
                ->join('portal.funcionario as f', 'f.ref_cod_pessoa_fj', '=', 'u.cod_usuario')
                ->leftJoin('cadastro.pessoa as p', 'p.idpes', '=', 'u.cod_usuario')
                ->where('u.ativo', 1)
                ->where('f.ativo', 1)
                ->orderBy('p.nome')
                ->orderBy('f.matricula')
                ->limit(400)
                ->get([
                    'u.cod_usuario as id',
                    'p.nome',
                    'f.matricula as login',
                ]);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $login = (string) ($r->login ?? '');
            $nome = trim((string) ($r->nome ?? ''));
            if ($nome === '') {
                $nome = $login !== '' ? $login : ('Usuário #'.$r->id);
            }
            $out[] = [
                'id' => (int) $r->id,
                'nome' => $nome,
                'login' => $login,
                'meta' => $login,
            ];
        }

        return self::comEscolas($out);
    }

    public static function pertenceEscola(int $usuarioId, string $escolaNome): bool
    {
        if ($usuarioId < 1 || $escolaNome === '') {
            return false;
        }
        if (! Schema::hasTable('pmieducar.escola_usuario')
            || ! Schema::hasTable('pmieducar.escola')
            || ! Schema::hasTable('cadastro.juridica')) {
            return true;
        }

        try {
            $cod = DB::table('pmieducar.escola')
                ->join('cadastro.juridica', 'cadastro.juridica.idpes', '=', 'pmieducar.escola.ref_idpes')
                ->where('cadastro.juridica.fantasia', $escolaNome)
                ->value('pmieducar.escola.cod_escola');
            if (! $cod) {
                return false;
            }

            return DB::table('pmieducar.escola_usuario')
                ->where('ref_cod_usuario', $usuarioId)
                ->where('ref_cod_escola', (int) $cod)
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    public static function podeSolicitarSemVinculo(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        try {
            $nivel = method_exists($user, 'getLevel') ? (int) $user->getLevel() : null;
            if ($nivel === null && isset($user->type)) {
                $nivel = (int) ($user->type->level ?? $user->type->nivel ?? 0) ?: null;
            }
            if ($nivel === null) {
                return false;
            }

            return in_array($nivel, [
                LegacyUserType::LEVEL_ADMIN,
                LegacyUserType::LEVEL_INSTITUTIONAL,
            ], true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<array{id:int,nome:string,login:string,meta?:string}>  $usuarios
     * @return list<array{id:int,nome:string,login:string,meta?:string,data:array{escolas:string}}>
     */
    private static function comEscolas(array $usuarios): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $u): int => (int) $u['id'], $usuarios)));
        $porUsuario = [];
        if ($ids !== [] && Schema::hasTable('pmieducar.escola_usuario')) {
            try {
                $rows = DB::table('pmieducar.escola_usuario')
                    ->whereIn('ref_cod_usuario', $ids)
                    ->get(['ref_cod_usuario', 'ref_cod_escola']);
                foreach ($rows as $r) {
                    $porUsuario[(int) $r->ref_cod_usuario][] = (int) $r->ref_cod_escola;
                }
            } catch (Throwable) {
                $porUsuario = [];
            }
        }

        foreach ($usuarios as &$usuario) {
            $escolas = $porUsuario[(int) $usuario['id']] ?? [];
            $usuario['data'] = ['escolas' => implode(',', $escolas)];
        }
        unset($usuario);

        return $usuarios;
    }

    /**
     * Pessoa da lista de solicitantes cuja escola contém o código da unidade.
     * Sem código (escola de demonstração), vale só o vínculo por nome, como na web.
     *
     * @return array{id:int,nome:string,login:string,meta?:string,data:array{escolas:string}}|null
     */
    private static function solicitanteDaEscola(int $id, ?int $cod, string $escola, ?User $ator): ?array
    {
        if (! self::pertenceEscola($id, $escola)) {
            return null;
        }

        foreach (self::solicitantes($ator) as $usuario) {
            if ((int) $usuario['id'] !== $id) {
                continue;
            }
            if ($cod === null || $cod < 1) {
                return $usuario;
            }
            $escolas = self::codigosEscola((string) ($usuario['data']['escolas'] ?? ''));
            if (in_array($cod, $escolas, true)) {
                return $usuario;
            }

            return null;
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private static function codigosEscola(string $lista): array
    {
        return array_values(array_filter(array_map(
            static fn (string $cod): int => (int) trim($cod),
            explode(',', $lista)
        ), static fn (int $cod): bool => $cod > 0));
    }

    /**
     * @return list<int>
     */
    private static function codigosDoUsuario(int $usuarioId): array
    {
        if ($usuarioId < 1 || ! Schema::hasTable('pmieducar.escola_usuario')) {
            return [];
        }
        try {
            return DB::table('pmieducar.escola_usuario')
                ->where('ref_cod_usuario', $usuarioId)
                ->pluck('ref_cod_escola')
                ->map(static fn ($cod): int => (int) $cod)
                ->filter(static fn (int $cod): bool => $cod > 0)
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array{id:int|null,nome:string}
     */
    private static function dadosUsuario(?User $user): array
    {
        if ($user === null) {
            return ['id' => null, 'nome' => 'sistema'];
        }

        return [
            'id' => (int) $user->id,
            'nome' => (string) ($user->name ?? $user->login ?? $user->email ?? 'Usuário'),
        ];
    }
}
