import { writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import path from "node:path";
import { fileURLToPath } from "node:url";
const here = path.dirname(fileURLToPath(import.meta.url));
const { chromium } = createRequire(import.meta.url)("C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const b = await chromium.launch();
const p = await b.newPage();
await p.setContent(`<html><body style="font-family:sans-serif"><h1>Cell Biology: Mitochondria</h1>
<p>The mitochondrion is the organelle that produces most of the cell's ATP through oxidative phosphorylation. It has a double membrane: the outer membrane and a highly folded inner membrane called cristae.</p>
<h2>Key points</h2><ul><li>The Krebs cycle takes place in the mitochondrial matrix.</li><li>The electron transport chain is embedded in the inner membrane.</li><li>Mitochondria contain their own circular DNA and ribosomes, supporting the endosymbiotic theory.</li></ul>
<table border="1" cellpadding="6"><tr><th>Stage</th><th>Location</th><th>Output</th></tr><tr><td>Glycolysis</td><td>Cytoplasm</td><td>2 ATP</td></tr><tr><td>Krebs cycle</td><td>Matrix</td><td>2 ATP, NADH</td></tr><tr><td>Electron transport</td><td>Inner membrane</td><td>about 26 ATP</td></tr></table>
<p>Exam tip: remember that oxygen is the final electron acceptor and is reduced to water.</p></body></html>`);
writeFileSync(path.join(here, ".work", "notes.pdf"), await p.pdf({ format: "A4" }));
await b.close();
writeFileSync(path.join(here, ".work", "notes.txt"), "Supply and demand\n\nThe law of demand states that, all else equal, a higher price reduces the quantity demanded. The law of supply states that a higher price increases the quantity supplied. The market clears at the equilibrium price where quantity demanded equals quantity supplied. A price ceiling below equilibrium creates a shortage; a price floor above equilibrium creates a surplus.\n");
writeFileSync(path.join(here, ".work", "notes.md"), "# Organic chemistry basics\n\n- Alkanes have only single bonds (C-C).\n- Alkenes contain at least one C=C double bond.\n- Functional groups determine reactivity: hydroxyl (-OH), carbonyl (C=O), carboxyl (-COOH).\n\nIsomers share a molecular formula but differ in structure.\n");
console.log("docs ok");
