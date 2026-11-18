# Traductor local de subtítulos

Este servicio ejecuta Argos Translate en la PC de procesamiento. Expone una
API compatible con las peticiones de texto de LibreTranslate que hace
`SubtitleTranslator`; no requiere un servidor externo ni una suscripción.
La instalación inicial descarga dependencias y el modelo inglés → español.
Después, la inferencia usa el modelo local y CPU.

Desde la raíz del repositorio, con Python 3.12 instalado:

```powershell
py -3.12 -m venv .tools/translator-venv
& .tools/translator-venv/Scripts/python.exe -m pip install -r processing/translator/requirements.txt
& .tools/translator-venv/Scripts/python.exe processing/translator/install_model.py
& .tools/translator-venv/Scripts/python.exe processing/translator/server.py --port 5031
```

Mantén esa terminal abierta. En la terminal que ejecuta la estación:

```powershell
$env:SUBTITLE_TRANSLATE_URL = 'http://127.0.0.1:5031/translate'
Invoke-RestMethod http://127.0.0.1:5031/health
```

En Linux, el equivalente del ejecutable del entorno es
`.tools/translator-venv/bin/python`. El servidor solo escucha en `127.0.0.1`.
Si estableces `SUBTITLE_TRANSLATE_KEY`, usa el mismo valor en ambos procesos;
no lo incluyas en archivos de trabajo, comandos de entrega ni logs.
El modelo queda en `.tools/argos-models`, fuera del control de versiones.

La estación conserva las pistas originales y añade español cuando hay una
pista inglesa y falta español. Si ya existe español, evita la traducción.
Conserva los tiempos y las etiquetas protegidas de los subtítulos; la calidad
lingüística depende del modelo y puede requerir revisión humana.

Pruebas del protocolo, sin descargar ni cargar el modelo:

```powershell
python processing/translator/test_server.py
```

Estas pruebas comprueban límites, tipos, autenticación, protección frente a
hosts ajenos y conservación de etiquetas. La inferencia real se verifica
aparte preparando un episodio inglés y comprobando el ASS español resultante.
El flujo de entrega está en [PC → Linux](../../docs/PC_A_LINUX.md).
