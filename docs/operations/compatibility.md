# Compatibilidade e SemVer

O NeoFramework segue [Versionamento Semântico (SemVer)](https://semver.org). Esta página define o que integra a superfície pública e o que pode mudar entre versões.

## Superfície pública garantida

Estão cobertos pela garantia de compatibilidade:

- Classes, interfaces, enums, atributos e funções **não** marcados com `@internal`.
- Assinaturas de métodos `public` e `protected` nessas classes.
- Nomes e formatos das chaves de configuração em `Config/*.php`.
- Nomes de comandos da CLI (`neof` e `neoorm`), suas opções e códigos de saída (`ExitCode`).
- Estrutura JSON de `--json`, Problem Details (RFC 9457) e logs estruturados.
- Nomes de eventos PSR-14 e seus payloads.
- Headers HTTP emitidos pelo framework.

**Não** fazem parte do contrato público (podem mudar em qualquer release):

- Símbolos marcados com `@internal`.
- Membros `private`, e `protected` em classes `final`.
- Formato interno dos arquivos gerados em `Cache/`.
- Texto livre de mensagens de exceção, logs ou saída humana da CLI (o *tipo* da exceção e os exit codes são públicos).
- Ordem interna de middlewares não declarados pela aplicação.

## Política de versões

- **Patch (`2.1.0 → 2.1.1`):** correções de bugs e alinhamentos à documentação sem quebra de assinatura.
- **Minor (`2.1.x → 2.2.0`):** novas classes, métodos, parâmetros opcionais, chaves de configuração, ampliação de constraints ou depreciações com substituto pronto.
- **Major (`2.x → 3.0.0`):** remoção ou renomeação de API pública, alteração incompatível de assinatura, mudança de default com impacto observável ou elevação da versão mínima do PHP.

## Ciclo de depreciação

APIs depreciadas recebem anotação `@deprecated` indicando explicitamente o substituto e continuam funcionando por toda a linha minor até serem removidas na próxima major.

A única exceção são correções de **segurança** que exijam quebra imediata para fechar um vetor real de vulnerabilidade.

## Versões do PHP

A versão mínima suportada (**PHP 8.4**) só muda em versões major. Versões mais novas do PHP (**8.5**, **8.6**, ...) são adicionadas à matriz contínua de CI conforme são lançadas.
