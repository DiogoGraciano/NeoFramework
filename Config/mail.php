<?php
declare(strict_types=1);
return ['host' => env('SMTP_SERVIDOR', ''), 'port' => (int) (env('SMTP_PORT') ?: 0), 'username' => env('SMTP_USUARIO', ''), 'password' => env('SMTP_SENHA', ''), 'encryption' => env('SMTP_ENCRYPTION', ''), 'from_address' => env('SMTP_EMAIL', ''), 'from_name' => env('SMTP_NOME', 'Site')];
