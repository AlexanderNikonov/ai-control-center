#!/usr/bin/env bash
source "$(dirname "${BASH_SOURCE[0]}")/scripts/compose-control-center.sh"
cc_start
cc_compose ps
