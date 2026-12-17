#!/usr/bin/env bash
exec /c/xampp/php/php.exe -d extension=zip -d extension=intl -d extension=gd -d extension=sodium -d memory_limit=-1 "$@"
