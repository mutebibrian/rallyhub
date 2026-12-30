#!/bin/bash
# Builds website/assets/rally-hub-brochure.pdf from tools/brochure/brochure.html (needs Node + Playwright).
#   bash tools/build_brochure.sh
cd "$(dirname "$0")/.." || exit 1
node -e "
const {chromium}=require('playwright');(async()=>{const b=await chromium.launch();const p=await b.newPage();
await p.goto('file://'+process.cwd()+'/tools/brochure/brochure.html',{waitUntil:'load'});
await p.pdf({path:'website/assets/rally-hub-brochure.pdf',format:'A4',printBackground:true,preferCSSPageSize:true});await b.close();})();" && echo "Built website/assets/rally-hub-brochure.pdf"
