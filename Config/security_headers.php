<?php
declare(strict_types=1);
return ['enabled' => (bool) env('SECURITY_HEADERS_ENABLED', true), 'vite_csp_relax' => (bool) env('VITE_CSP_RELAX', true)];
