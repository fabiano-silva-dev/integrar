<?php

namespace App\Http\Controllers\Traits;

use Illuminate\Support\Facades\Auth;

trait MenuTrait
{
    private function podeAcessarItemMenu(array $item, string $role): bool
    {
        if (\App\Services\AcessoEmpresas::restrito() && ($item['acesso_integral'] ?? false)) {
            return false;
        }
        if (!isset($item['roles']) || !is_array($item['roles']) || empty($item['roles'])) {
            return true;
        }

        if ($role === 'super_admin') {
            return true;
        }

        return in_array($role, $item['roles'], true);
    }

    public function getMenuOptions()
    {
        $user = Auth::user();
        $role = $user->role ?? 'operador';

        $menuItems = [
            [
                'id' => 'cadastros',
                'name' => 'Cadastros',
                'icon' => 'folder',
                'items' => [
                    [
                        'name' => 'Empresas',
                        'icon' => 'building',
                        'url' => route('empresas'),
                        'active' => request()->routeIs('empresas*'),
                    ],
                    [
                        'name' => 'Usuários',
                        'icon' => 'users',
                        'url' => route('usuarios'),
                        'acesso_integral' => true,
                        'active' => request()->routeIs('usuarios*'),
                        'roles' => ['admin', 'gerente'],
                    ],
                    [
                        'name' => 'Plano de Contas',
                        'icon' => 'document',
                        'url' => route('plano-contas'),
                        'active' => request()->routeIs('plano-contas*'),
                    ],
                ],
            ],
            [
                'id' => 'importacao',
                'name' => 'Importação',
                'icon' => 'import',
                'items' => [
                    [
                        'name' => 'Importação de Extratos',
                        'icon' => 'document',
                        'url' => route('importador-avancado'),
                        'active' => request()->routeIs('importador-avancado*'),
                    ],
                    [
                        'name' => 'Importação Personalizada',
                        'icon' => 'sliders',
                        'url' => route('importador-personalizado'),
                        'active' => request()->routeIs('importador-personalizado*'),
                        'title' => 'Importação personalizada de CSV, XLS, XLSX ou PDF',
                    ],
                    [
                        'name' => 'Importações anteriores',
                        'icon' => 'clock',
                        'url' => route('importacoes'),
                        'active' => request()->routeIs('importacoes*'),
                    ],
                ],
            ],
            [
                'id' => 'conversao',
                'name' => 'Conversão',
                'icon' => 'convert',
                'items' => [
                    [
                        'name' => 'PDF para OFX',
                        'icon' => 'document',
                        'url' => route('conversao-pdf-ofx'),
                        'active' => request()->routeIs('conversao-pdf-ofx'),
                        'title' => 'Converte extrato PDF para arquivo OFX',
                    ],
                    [
                        'name' => 'Histórico de conversões',
                        'icon' => 'clock',
                        'url' => route('conversoes-extrato'),
                        'active' => request()->routeIs('conversoes-extrato*'),
                        'title' => 'Consulta conversões PDF para OFX realizadas',
                    ],
                ],
            ],
            [
                'id' => 'lancamentos',
                'name' => 'Lançamentos',
                'icon' => 'table',
                'items' => [
                    [
                        'name' => 'Tabela de lançamentos',
                        'icon' => 'table',
                        'url' => route('tabela'),
                        'active' => request()->routeIs('tabela*'),
                    ],
                    [
                        'name' => 'Ajustes de lançamentos em massa',
                        'icon' => 'sliders',
                        'url' => route('lancamentos.ajustes-massa'),
                        'active' => request()->routeIs('lancamentos.ajustes-massa*'),
                        'title' => 'Altera conta, histórico ou terceiro em lote conforme filtros',
                    ],
                ],
            ],
            [
                'id' => 'regras-amarracao',
                'name' => 'Regras de Amarração',
                'icon' => 'link',
                'items' => [
                    [
                        'name' => 'Descrições',
                        'icon' => 'document',
                        'url' => route('regras-amarracao'),
                        'active' => request()->routeIs('regras-amarracao*'),
                        'title' => 'Regras de amarração por descrição do extrato',
                    ],
                    [
                        'name' => 'Terceiros',
                        'icon' => 'user-group',
                        'url' => route('terceiros'),
                        'active' => request()->routeIs('terceiros*'),
                    ],
                ],
            ],
            [
                'id' => 'automacao-fiscal',
                'name' => 'Automação Fiscal',
                'icon' => 'document',
                'items' => [
                    [
                        'name' => 'Painel',
                        'icon' => 'table',
                        'url' => route('automacao-fiscal.painel'),
                        'active' => request()->routeIs('automacao-fiscal.painel'),
                    ],
                    [
                        'name' => 'Executar consulta',
                        'icon' => 'document',
                        'url' => route('automacao-fiscal.executar'),
                        'active' => request()->routeIs('automacao-fiscal.executar') || request()->routeIs('automacao-fiscal.execucao'),
                        'title' => 'Salvar parâmetros e acompanhar processamento da automação',
                        'roles' => ['admin'],
                    ],
                    [
                        'name' => 'Consultas avulsas',
                        'icon' => 'document',
                        'url' => route('automacao-fiscal.avulsas'),
                        'active' => request()->routeIs('automacao-fiscal.avulsas') || request()->routeIs('automacao-fiscal.avulsa'),
                        'title' => 'Consultas pontuais para teste e implantação (sem empresa/portal)',
                        'roles' => ['super_admin'],
                    ],
                    [
                        'name' => 'Notas fiscais',
                        'icon' => 'document',
                        'url' => route('automacao-fiscal.analises'),
                        'active' => request()->routeIs('automacao-fiscal.analises') || request()->routeIs('automacao-fiscal.analise'),
                        'title' => 'NF-e e NFS-e por empresa, portal e competência',
                    ],

                ],
            ],
            [
                'id' => 'nfse-emissao',
                'name' => 'Central de Emissão de NFS-e',
                'icon' => 'document',
                'items' => [
                    [
                        'name' => 'Central de Emissão de NFS-e',
                        'url' => route('nfse.inicio'),
                        'icon' => 'document',
                        'active' => request()->routeIs('nfse.*'),
                        'nova_aba' => true,
                    ],
                ],
            ],
            [
                'id' => 'documentos',
                'name' => 'Drive contábil',
                'icon' => 'folder',
                'items' => [
                    [
                        'name' => 'Arquivos das empresas',
                        'icon' => 'folder',
                        'url' => route('documentos'),
                        'active' => request()->routeIs('documentos'),
                        'title' => 'Arquivos das empresas recebidos pelo WhatsApp',
                    ],
                ],
            ],
            [
                'id' => 'exportacao',
                'name' => 'Exportação',
                'icon' => 'export',
                'items' => [
                    [
                        'name' => 'Exportador',
                        'icon' => 'export',
                        'url' => route('exportador'),
                        'active' => request()->routeIs('exportador*'),
                    ],
                ],
            ],
            [
                'id' => 'administracao',
                'name' => 'Administração',
                'icon' => 'cog',
                'items' => [
                    [
                        'name' => 'Escritórios',
                        'icon' => 'building',
                        'url' => route('empresas-operadoras'),
                        'active' => request()->routeIs('empresas-operadoras*'),
                        'roles' => ['super_admin'],
                    ],
                    [
                        'name' => 'Configurações da plataforma',
                        'icon' => 'cog',
                        'url' => route('plataforma.configuracoes'),
                        'active' => request()->routeIs('plataforma.configuracoes'),
                        'title' => 'Chaves de serviços pagos pela plataforma',
                        'roles' => ['super_admin'],
                    ],
                    [
                        'name' => 'Históricos padrão por layout',
                        'icon' => 'document',
                        'url' => route('historicos-padrao-layout'),
                        'acesso_integral' => true,
                        'active' => request()->routeIs('historicos-padrao-layout*'),
                        'roles' => ['admin'],
                    ],
                    [
                        'name' => 'Configurações',
                        'url' => route('configuracoes.automacao-fiscal'),
                        'acesso_integral' => true,
                        'icon' => 'cog',
                        'active' => request()->routeIs('configuracoes.automacao-fiscal*'),
                        'roles' => ['admin', 'gerente'],
                    ],
                    [
                        'name' => 'Homologação de NFS-e',
                        'url' => route('configuracoes.nfse'),
                        'acesso_integral' => true,
                        'icon' => 'document',
                        'active' => request()->routeIs('configuracoes.nfse')
                            || request()->routeIs('nfse.acessos')
                            || request()->routeIs('nfse.simulacoes')
                            || request()->routeIs('nfse.homologacao*')
                            || request()->routeIs('nfse.fila-homologacao')
                            || request()->routeIs('nfse.perfis-tributarios'),
                        'roles' => ['admin', 'gerente'],
                    ],
                    [
                        'name' => 'WhatsApp e Drive',
                        'url' => route('documentos.whatsapp'),
                        'acesso_integral' => true,
                        'icon' => 'folder',
                        'active' => request()->routeIs('documentos.whatsapp')
                            || request()->routeIs('documentos.grupos')
                            || request()->routeIs('documentos.drive')
                            || request()->routeIs('documentos.ia')
                            || request()->routeIs('documentos.recebidos')
                            || request()->routeIs('documentos.log')
                            || request()->routeIs('oauth.google.*'),
                        'title' => 'Configurar recebimento de documentos',
                        'roles' => ['admin', 'gerente'],
                    ],
                    // O número de atendimento é do escritório: aparece só quando a plataforma liberou o módulo para ele.
                    ...(\App\Services\EmissorVirtual\AutorizacaoEmissorVirtual::moduloHabilitado() ? [[
                        'name' => 'Emissor Virtual (WhatsApp)',
                        'url' => route('configuracoes.emissor-virtual'),
                        'acesso_integral' => true,
                        'icon' => 'cog',
                        'active' => request()->routeIs('configuracoes.emissor-virtual'),
                        'title' => 'Número de atendimento e empresas que pedem notas pelo WhatsApp',
                        'roles' => ['admin', 'gerente'],
                    ]] : []),
                    [
                        'name' => 'Logs',
                        'url' => '#',
                        'icon' => 'document',
                        'active' => false,
                        'class' => 'text-gray-400 cursor-not-allowed',
                        'disabled' => true,
                        'note' => 'Em breve',
                    ],
                    [
                        'name' => 'Acessos',
                        'url' => '#',
                        'icon' => 'users',
                        'active' => false,
                        'class' => 'text-gray-400 cursor-not-allowed',
                        'disabled' => true,
                        'note' => 'Em breve',
                    ],
                ],
            ],
        ];

        $menuItems = array_values(array_filter(array_map(function ($menu) use ($role) {
            $items = $menu['items'] ?? [];
            $menu['items'] = array_values(array_filter($items, function ($item) use ($role) {
                return $this->podeAcessarItemMenu($item, $role);
            }));

            return !empty($menu['items']) ? $menu : null;
        }, $menuItems)));

        return $menuItems;
    }

    public function getUserData()
    {
        $user = Auth::user();

        return [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'initial' => strtoupper(substr($user->name, 0, 1)),
        ];
    }
}
