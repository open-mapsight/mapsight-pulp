/**
 * Copies the built dashboard interface into ../web/, so JobsDashboard can serve it without npm on the host:
 *
 * - @mapsight/app-shell (its dist/: JS modules, CSS, fonts) to web/app-shell/;
 * - this interface (dist/: JS modules, CSS) to web/jobs-ui/, with its `@mapsight/app-shell` imports pointed at
 *   ../app-shell/index.js.
 *
 * Source maps are left out. web/versions.json records the app shell's version.
 *
 * Run `pnpm run vendor`, which builds first.
 */
import {existsSync, mkdirSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync} from "node:fs";
import {createRequire} from "node:module";
import path from "node:path";
import {fileURLToPath} from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const web = path.resolve(root, "..", "web");
const require = createRequire(import.meta.url);

// The package exports no package.json; its entry point is dist/index.js.
const appShellPackage = path.dirname(path.dirname(require.resolve("@mapsight/app-shell")));
const sources = {
	"app-shell": path.join(appShellPackage, "dist"),
	"jobs-ui": path.join(root, "dist"),
} as const;

for (const [name, directory] of Object.entries(sources)) {
	if (!existsSync(path.join(directory, "index.js"))) {
		console.error(`No built ${name} at ${directory}. Run \`pnpm run vendor\`, which builds first.`);
		process.exit(1);
	}
}

function files(directory: string, prefix = ""): Array<string> {
	const found: Array<string> = [];
	for (const entry of readdirSync(path.join(directory, prefix)).sort()) {
		const relative = prefix === "" ? entry : `${prefix}/${entry}`;
		if (statSync(path.join(directory, relative)).isDirectory()) {
			found.push(...files(directory, relative));
		} else if (/\.(js|css|woff2|txt)$/.test(relative)) {
			found.push(relative);
		}
	}

	return found.sort();
}

for (const [name, directory] of Object.entries(sources)) {
	const destination = path.join(web, name);
	rmSync(destination, {recursive: true, force: true});

	const copied = files(directory);
	for (const relative of copied) {
		let content: string | Buffer = readFileSync(path.join(directory, relative));

		if (relative.endsWith(".js")) {
			let text = content.toString("utf8").replace(/\n\/\/# sourceMappingURL=\S+\s*$/, "\n");
			if (name === "jobs-ui") {
				const target = `${"../".repeat(relative.split("/").length)}app-shell/index.js`;
				text = text.replaceAll(`from "@mapsight/app-shell"`, `from "${target}"`);
				text = text.replaceAll(`from '@mapsight/app-shell'`, `from "${target}"`);
			}
			content = text;
		}

		mkdirSync(path.dirname(path.join(destination, relative)), {recursive: true});
		writeFileSync(path.join(destination, relative), content);
	}

	console.log(`Vendored ${name}: ${copied.length} files into ${path.relative(process.cwd(), destination)}`);
}

const {version} = JSON.parse(readFileSync(path.join(appShellPackage, "package.json"), "utf8")) as {version: string};
writeFileSync(path.join(web, "versions.json"), `${JSON.stringify({"@mapsight/app-shell": version}, null, 4)}\n`);
