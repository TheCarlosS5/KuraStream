"""Install the official English-Spanish Argos model in an explicit local directory."""
import argparse
import hashlib
import json
import os
from pathlib import Path


def configure(model_dir: Path) -> None:
    root = model_dir.parent
    os.environ["ARGOS_PACKAGE_DIR"] = str(model_dir)
    os.environ["XDG_DATA_HOME"] = str(root / "argos-data")
    os.environ["XDG_CACHE_HOME"] = str(root / "argos-cache")
    os.environ["STANZA_RESOURCES_DIR"] = str(root / "stanza")
    os.environ["ARGOS_DEVICE_TYPE"] = "cpu"


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--model-dir", type=Path, default=Path(__file__).resolve().parents[2] / ".tools" / "argos-models")
    args = parser.parse_args()
    model_dir = args.model_dir.resolve()
    configure(model_dir)
    import argostranslate.package
    import importlib.metadata

    installed = [p for p in argostranslate.package.get_installed_packages()
                 if p.from_code == "en" and p.to_code == "es"]
    downloaded_hash = None
    if not installed:
        argostranslate.package.update_package_index()
        candidates = [p for p in argostranslate.package.get_available_packages()
                      if p.from_code == "en" and p.to_code == "es"]
        if not candidates:
            raise RuntimeError("The official package index has no English-Spanish model")
        package = candidates[-1]
        archive = Path(package.download())
        downloaded_hash = hashlib.sha256(archive.read_bytes()).hexdigest()
        argostranslate.package.install_from_path(archive)
        installed = [p for p in argostranslate.package.get_installed_packages()
                     if p.from_code == "en" and p.to_code == "es"]
    if not installed:
        raise RuntimeError("English-Spanish model installation did not complete")
    print(json.dumps({"status": "installed", "engine": "argos", "source": "en", "target": "es",
                      "engine_version": importlib.metadata.version("argostranslate"),
                      "model_version": str(installed[0].package_version),
                      "download_sha256": downloaded_hash}, ensure_ascii=False))


if __name__ == "__main__":
    main()
