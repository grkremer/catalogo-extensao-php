"""Envia o catálogo para a página do INF por SFTP.

    python publicar.py --simular   # mostra o que seria enviado
    python publicar.py             # envia

Vai para public_html/catalogo-extensao/ da conta rpribas em html.inf.ufrgs.br,
publicado em https://www.inf.ufrgs.br/~rpribas/catalogo-extensao/. Usa a chave
SSH ~/.ssh/id_lobogames (a mesma do SuperApp LoBoGames). A pasta cache/ do
servidor não é tocada: o PHP a cria e a renova sozinho.
"""
import argparse
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

RAIZ = Path(__file__).resolve().parent
ARQUIVOS = ["index.php", "catalogo.php", "css/site.css"]


def cliente_sftp() -> str:
    # No Windows, o sftp do sistema usa o ssh-agent do Windows; o do Git Bash não.
    sistema = Path(os.environ.get("SystemRoot", r"C:\Windows")) / "System32" / "OpenSSH" / "sftp.exe"
    if os.name == "nt" and sistema.exists():
        return str(sistema)
    return shutil.which("sftp") or "sftp"


def main():
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--host", default="html.inf.ufrgs.br")
    p.add_argument("--usuario", default="rpribas")
    p.add_argument("--destino", default="public_html/catalogo-extensao")
    p.add_argument("--chave", default=str(Path.home() / ".ssh" / "id_lobogames"))
    p.add_argument("--simular", action="store_true", help="só mostra os comandos")
    args = p.parse_args()

    destino = args.destino.strip("/")
    # o guia do INF exige leitura global nos arquivos e execução nas pastas
    comandos = [f'-mkdir "{destino}"', f'chmod 755 "{destino}"',
                f'-mkdir "{destino}/css"', f'chmod 755 "{destino}/css"']
    for rel in ARQUIVOS:
        comandos.append(f'put "{(RAIZ / rel).as_posix()}" "{destino}/{rel}"')
        comandos.append(f'chmod 644 "{destino}/{rel}"')

    if args.simular:
        print("\n".join(comandos))
        return

    with tempfile.NamedTemporaryFile("w", suffix=".sftp", delete=False, encoding="utf8") as f:
        f.write("\n".join(comandos) + "\n")
        lote = f.name
    try:
        chave = ["-i", args.chave] if Path(args.chave).exists() else []
        r = subprocess.run([cliente_sftp(), "-oBatchMode=no", *chave, "-b", lote,
                            f"{args.usuario}@{args.host}"])
    finally:
        Path(lote).unlink(missing_ok=True)
    sys.exit(r.returncode)


if __name__ == "__main__":
    main()
