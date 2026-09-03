<?php

namespace App\View\Layout;

use NeoFramework\Core\Abstract\Layout;

class Main extends Layout
{
    /**
     * Sem entradas declaradas, {neof_vite} usa a lista de Config/vite.config.php.
     * Um layout de outra área declara a sua:
     *
     *     protected array $viteEntrypoints = ['resources/js/admin.js'];
     */
    public function __construct(string $titulo = 'NeoFramework', string $conteudo = '')
    {
        $this->setTemplate('main.html');

        $this->tpl->TITULO = $titulo;
        $this->tpl->CONTEUDO = $conteudo;
    }
}
