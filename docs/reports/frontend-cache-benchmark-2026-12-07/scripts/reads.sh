#!/bin/sh
# reads.sh <variant>: warm-up, steady at 25 it/s with RSC 0.6, ramp to saturation with RSC 0.6 (and for A a steady with RSC 0).
v=$1; M=/private/tmp/claude-501/s/426937647106/scratchpad/abc/measure.sh
sh $M $v warmup warmup.js -e WARMUP_RATE=10 -e WARMUP_SECONDS=120 -e WARMUP_CHECKOUTS=1 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null
sh $M $v steady-rsc06 steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6
[ "$v" = A ] && sh $M $v steady-rsc0 steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=180 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0
sh $M $v ramp-rsc06 saturate.js -e RAMP_START_RATE=10 -e RAMP_RATE_STEP=10 -e RAMP_STEP_SECONDS=30 -e RSC_NAVIGATION_SHARE=0.6
echo READS DONE
