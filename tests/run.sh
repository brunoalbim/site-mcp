#!/bin/sh
# Sintaxe de todos os arquivos e todos os testes, com todos os avisos ligados.
# Reprova se algum teste falhar ou imprimir Deprecated, Warning ou Notice.
set -e
cd "$(dirname "$0")/.."
php -v | head -n 1
find . -name '*.php' -not -path './.git/*' -print0 | xargs -0 -n1 php -l >/dev/null
falhou=0
for teste in tests/*_test.php; do
	saida="$(php -d error_reporting=-1 -d display_errors=1 "$teste" 2>&1)" || { echo "$saida"; echo "FALHOU: $teste"; falhou=1; continue; }
	if echo "$saida" | grep -Eq '(Deprecated|Warning|Notice):'; then
		echo "$saida" | grep -E '(Deprecated|Warning|Notice):'
		echo "AVISO: $teste"
		falhou=1
	else
		echo "ok: $teste"
	fi
done
exit "$falhou"
