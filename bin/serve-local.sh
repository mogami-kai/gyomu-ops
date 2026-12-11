#!/bin/sh
# 手元で画面を試す（架空のデータの DB。bin/seed-demo.php）
cd "$(dirname "$0")/.." && APP_ENV=local exec php -S 127.0.0.1:8091 -t public public/index.php
