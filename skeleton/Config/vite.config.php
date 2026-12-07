<?php

return [
    // Entradas injetadas em {neof_vite}. Cada uma precisa constar em
    // build.rollupOptions.input no vite.config.js, com o mesmo caminho.
    //
    // Um layout de outra área declara as suas próprias:
    //
    //     protected array $viteEntrypoints = ['resources/js/admin.js'];
    'entrypoints' => [
        'resources/css/app.css',
        'resources/js/app.js',
    ],

    // Subdiretório de public/ escrito pelo build. Espelha BUILD_DIR no vite.config.js.
    'build_path' => 'build',

    // Arquivo criado pelo dev server, relativo à raiz do projeto.
    'hot_file' => 'hot',
];
