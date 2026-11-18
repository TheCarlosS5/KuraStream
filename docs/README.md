# Documentación de KuraStream

Índice de lo que hay escrito y dónde está. El [README](../README.md) de la raíz cubre qué es el proyecto, la instalación
rápida, las variables de entorno y el modelo de seguridad.

## Por tema

| Quiero... | Documento |
|---|---|
| Instalar o desplegar (Docker, Debian, nginx + PHP-FPM, respaldos, HTTPS local) | [deploy/README.md](../deploy/README.md) |
| Entender el backend: capas, rutas de la API, migraciones, worker | [BACKEND.md](BACKEND.md) |
| Tareas del día a día: scripts, intros/créditos, versión de assets, pruebas, CI | [MANTENIMIENTO.md](MANTENIMIENTO.md) |
| Preparar medios en Windows y entregarlos a Linux, con subtítulos, miniaturas y borrado verificado | [PC_A_LINUX.md](PC_A_LINUX.md) |
| Formato exacto de peticiones y respuestas de la API (catálogo, progreso, fiestas...) | [android/API_CONTRACT.md](android/API_CONTRACT.md) |
| La app Android: compilar, firmar, publicar una versión | [android/README.md](../android/README.md) |
| Arquitectura de la app Android y de su reproductor | [android/ARCHITECTURE.md](android/ARCHITECTURE.md), [android/PLAYER_ARCHITECTURE.md](android/PLAYER_ARCHITECTURE.md) |
| Seguridad y pruebas de la app Android | [android/SECURITY.md](android/SECURITY.md), [android/TEST_MATRIX.md](android/TEST_MATRIX.md) |
| Pruebas de carga | [tests/load/README.md](../tests/load/README.md) |
| Reglas para agentes de IA que trabajen en el repo | [AGENTS.md](../AGENTS.md) |
| Licencias de terceros | [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) |

## Histórico

`docs/superpowers/specs/` y `docs/superpowers/plans/` guardan el diseño y el plan de cada función tal como se
escribieron en su momento (julio a octubre de 2026). Sirven para saber *por qué* algo se hizo así; no se actualizan
cuando el código cambia, así que ante la duda manda el código.
