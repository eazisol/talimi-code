cd "c:/Eazisols/Talimi Ai Learning/e2e/live"
export LIVE_ADMIN_EMAIL=admin@talimi.co LIVE_ADMIN_PASSWORD='Admin!@123456789'
for s in s03-study s04-social s05-realtime s06-features s07-admin s08-misc s12-closeouts s13-notested s10-ui s11-ui-flows s09-video-ui; do
  echo "=== $s $(date -u +%T)" >> .work/d3-seq.log
  node $s.mjs > .work/d3-$s.log 2>&1
  echo "exit $? $(date -u +%T)" >> .work/d3-seq.log
done
echo ALLDONE >> .work/d3-seq.log
