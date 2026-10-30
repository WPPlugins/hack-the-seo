#!/usr/bin/env node
'use strict';
/*
 * Hack The SEO pour Claude Desktop (extension .mcpb).
 *
 * Relais entre Claude Desktop, qui parle MCP sur l'entree/sortie standard, et le
 * serveur MCP de l'extension WordPress GRATUITE, qui parle MCP en HTTP avec un
 * en-tete « Authorization: Basic » (mot de passe d'application WordPress).
 *
 * Pourquoi un relais : le fichier claude_desktop_config.json n'accepte que des
 * serveurs lances par une commande (schema verifie dans Claude Desktop 4.29.0),
 * et les en-tetes fixes des connecteurs de claude.ai sont en beta restreinte.
 * Claude Desktop fait tourner cette extension avec son propre Node : rien a
 * installer chez le client.
 *
 * Aucune dependance : uniquement les modules de Node.
 *
 * Si l'adresse ou la cle ne marchent pas, le relais ne plante pas : il se presente
 * a Claude avec un seul outil, « hack-the-seo-verifier-connexion », qui dit en
 * francais ce qui bloque et quoi faire, puis rebranche le site quand c'est regle.
 */
const http = require('node:http');
const https = require('node:https');
const readline = require('node:readline');

const VERSION = '1.1.0';
const ROUTE = '/wp-json/htsfree/v1/mcp';
const TIMEOUT_MS = 60000;
/* Langue des messages : le paquet anglais pose HTS_LANG=en dans son manifest (30/10/2026).
   Sans elle, tout reste en français, comme la 1.0.0. */
const EN = process.env.HTS_LANG === 'en';
const t = (fr, en) => (EN ? en : fr);
const OUTIL_DIAG = t('hack-the-seo-verifier-connexion', 'hack-the-seo-check-connection');
/* Libellés relevés dans Claude Desktop 4.29.0 : « Paramètres », « Configurer » / « Settings », « Configure ». */
const REGLAGES = t('Dans Claude : Paramètres > Extensions > Hack The SEO > Configurer.', 'In Claude: Settings > Extensions > Hack The SEO > Configure.');
const ECRAN_CLE = t('Dans WordPress : Hack The SEO > Connexion IA.', 'In WordPress: Hack The SEO > AI connection.');
const ECRAN_CLE_MIN = t('dans WordPress : Hack The SEO > Connexion IA.', 'in WordPress: Hack The SEO > AI connection.');

function log(...a) {
	process.stderr.write('[hack-the-seo] ' + a.join(' ') + '\n');
}

/* L'adresse affichée par le plugin, ou simplement l'adresse du site : on
   complète avec la route du serveur si elle manque. */
function lireAdresse(brut) {
	let u = String(brut || '').trim();
	if (!u) {
		return null;
	}
	if (!/^https?:\/\//i.test(u)) {
		u = 'https://' + u;
	}
	let p;
	try {
		p = new URL(u);
	} catch (e) {
		return null;
	}
	if (!/\/wp-json\//.test(p.pathname) && !p.searchParams.has('rest_route')) {
		p.pathname = p.pathname.replace(/\/+$/, '') + ROUTE;
	}
	return p;
}

/* La clé collée telle que le plugin l'affiche (« Basic … »), la ligne entière
   (« Authorization: Basic … »), la clé seule, ou « identifiant:mot de passe ». */
function lireCle(brut) {
	let k = String(brut || '').trim().replace(/^authorization\s*:\s*/i, '');
	if (!k) {
		return null;
	}
	if (/^basic\s+/i.test(k)) {
		return 'Basic ' + k.replace(/^basic\s+/i, '').trim();
	}
	if (k.includes(':')) {
		return 'Basic ' + Buffer.from(k, 'utf8').toString('base64');
	}
	return 'Basic ' + k;
}

const ADRESSE = lireAdresse(process.env.HTS_SITE_URL);
const CLE = lireCle(process.env.HTS_KEY);

function poster(url, corps, entetes, sauts) {
	return new Promise((resolve, reject) => {
		const lib = url.protocol === 'http:' ? http : https;
		const data = Buffer.from(corps, 'utf8');
		const req = lib.request(url, {
			method: 'POST',
			headers: Object.assign({}, entetes, { 'Content-Length': data.length }),
			timeout: TIMEOUT_MS,
		}, (res) => {
			const morceaux = [];
			res.on('data', (c) => morceaux.push(c));
			res.on('error', reject);
			res.on('end', () => {
				const corpsRecu = Buffer.concat(morceaux).toString('utf8');
				/* Redirection (http vers https, www) : on la suit SEULEMENT sur le même
				   site, sinon la clé partirait chez un autre. */
				if ([301, 302, 307, 308].includes(res.statusCode) && res.headers.location && sauts < 3) {
					let cible;
					try {
						cible = new URL(res.headers.location, url);
					} catch (e) {
						return resolve({ status: res.statusCode, headers: res.headers, body: corpsRecu });
					}
					const nu = (h) => h.replace(/^www\./i, '').toLowerCase();
					if (nu(cible.hostname) === nu(url.hostname)) {
						return poster(cible, corps, entetes, sauts + 1).then(resolve, reject);
					}
				}
				resolve({ status: res.statusCode, headers: res.headers, body: corpsRecu });
			});
		});
		req.on('timeout', () => req.destroy(Object.assign(new Error(t('délai dépassé', 'timed out')), { code: 'ETIMEDOUT' })));
		req.on('error', reject);
		req.end(data);
	});
}

/* Réponse JSON simple, tableau JSON, ou flux SSE (« data: … »). */
function messagesDe(res) {
	const type = String(res.headers['content-type'] || '');
	const corps = res.body.trim();
	if (!corps) {
		return [];
	}
	if (type.includes('text/event-stream')) {
		const out = [];
		for (const bloc of corps.split(/\r?\n\r?\n/)) {
			const data = bloc.split(/\r?\n/)
				.filter((l) => l.startsWith('data:'))
				.map((l) => l.slice(5).replace(/^ /, ''))
				.join('\n');
			if (data) {
				out.push(JSON.parse(data));
			}
		}
		return out;
	}
	const v = JSON.parse(corps);
	return Array.isArray(v) ? v : [v];
}

function probleme(status) {
	if (status === 401) {
		return t('Le site refuse la clé (code 401). ', 'The site rejects the key (code 401). ') + ECRAN_CLE
			+ t(' Créez une nouvelle clé, puis collez-la à la place de l\'ancienne. ', ' Create a new key, then paste it in place of the old one. ') + REGLAGES;
	}
	/* Les clés de l'écran Connexion IA ne valent que pour l'adresse du serveur :
	   un 403 avec une clé acceptée veut presque toujours dire une adresse mal recopiée. */
	if (status === 403) {
		return t('Le site refuse l\'accès à cette adresse (code 403). Recopiez l\'adresse affichée ', 'The site refuses access to this address (code 403). Copy the address shown ')
			+ ECRAN_CLE_MIN + t(' Si elle est juste, créez une nouvelle clé. ', ' If it is right, create a new key. ') + REGLAGES;
	}
	if (status === 404) {
		return t('Adresse introuvable (code 404). Vérifiez que l\'extension Hack The SEO est active sur le site,', 'Address not found (code 404). Check that the Hack The SEO plugin is active on the site,')
			+ t(' et recopiez l\'adresse affichée ', ' and copy the address shown ') + ECRAN_CLE_MIN + ' ' + REGLAGES;
	}
	if (status === 503) {
		return t('Le serveur de connexion du site est indisponible (code 503). Réessayez dans quelques minutes.', 'The site\'s connection server is unavailable (code 503). Try again in a few minutes.');
	}
	return t('Le site a répondu par une erreur (code ', 'The site answered with an error (code ') + status + ').';
}

function problemeReseau(e) {
	const c = e && e.code ? e.code : '';
	if (c === 'ENOTFOUND' || c === 'EAI_AGAIN') {
		return t('Site introuvable : l\'adresse est sans doute mal recopiée. ', 'Site not found: the address was probably mistyped. ') + REGLAGES;
	}
	if (c === 'ETIMEDOUT') {
		return t('Le site ne répond pas (plus de 60 secondes). Réessayez plus tard.', 'The site does not answer (more than 60 seconds). Try again later.');
	}
	if (c === 'ECONNREFUSED' || c === 'ECONNRESET') {
		return t('Le site refuse la connexion (', 'The site refuses the connection (') + c + t('). Vérifiez que le site est en ligne.', '). Check that the site is online.');
	}
	if (e instanceof SyntaxError) {
		return t('Le site a répondu autre chose que ce qu\'attend Claude (souvent une page de cache ou de sécurité).', 'The site answered something other than what Claude expects (often a cache or security page).')
			+ t(' Vérifiez l\'adresse : elle doit être celle affichée ', ' Check the address: it must be the one shown ') + ECRAN_CLE_MIN;
	}
	return t('Connexion impossible au site (', 'Cannot connect to the site (') + (c || (e && e.message) || t('erreur inconnue', 'unknown error')) + ').';
}

function ecrire(m) {
	process.stdout.write(JSON.stringify(m) + '\n');
}

function erreur(id, message) {
	ecrire({ jsonrpc: '2.0', id, error: { code: -32000, message } });
}

let session = null;
let protocole = null;
let demandeInit = null;
let diagnostic = null; // texte du problème quand le site n'est pas branché

async function envoyer(m, rejouer) {
	const entetes = {
		'Content-Type': 'application/json',
		'Accept': 'application/json, text/event-stream',
		'Authorization': CLE,
		'User-Agent': 'HackTheSEO-Claude/' + VERSION,
	};
	if (session) {
		entetes['Mcp-Session-Id'] = session;
	}
	if (protocole) {
		entetes['MCP-Protocol-Version'] = protocole;
	}
	const res = await poster(ADRESSE, JSON.stringify(m), entetes, 0);
	if (res.headers['mcp-session-id']) {
		session = String(res.headers['mcp-session-id']);
	}
	/* Session expirée côté site : on se représente, puis on renvoie la demande. */
	if (res.status === 404 && session && rejouer && m.method !== 'initialize' && demandeInit) {
		session = null;
		await brancher();
		return envoyer(m, false);
	}
	return res;
}

/* Initialise la session avec le site. Renvoie la réponse du site, ou lève une
   erreur dont le message est le problème à expliquer. */
async function brancher() {
	if (!ADRESSE || !CLE) {
		throw new Error(t('L\'adresse ou la clé de connexion manque. ', 'The connection address or key is missing. ') + ECRAN_CLE
			+ t(' Copiez l\'adresse et la clé, puis : ', ' Copy the address and the key, then: ') + REGLAGES.replace(t('Dans Claude : ', 'In Claude: '), ''));
	}
	session = null;
	protocole = null;
	let res;
	try {
		res = await envoyer(demandeInit, false);
	} catch (e) {
		throw new Error(problemeReseau(e));
	}
	if (res.status >= 400) {
		throw new Error(probleme(res.status));
	}
	let reponse;
	try {
		reponse = messagesDe(res).find((x) => x && x.id === demandeInit.id);
	} catch (e) {
		throw new Error(problemeReseau(e));
	}
	if (!reponse || !reponse.result) {
		throw new Error(reponse && reponse.error ? t('Le site a refusé la connexion : ', 'The site refused the connection: ') + reponse.error.message : problemeReseau(new SyntaxError()));
	}
	protocole = reponse.result.protocolVersion || null;
	await envoyer({ jsonrpc: '2.0', method: 'notifications/initialized' }, false).catch(() => {});
	return reponse;
}

/* Mode « non branché » : un seul outil, qui explique et retente. */
async function repondreDiagnostic(m) {
	if (m.method === 'initialize') {
		return ecrire({
			jsonrpc: '2.0',
			id: m.id,
			result: {
				protocolVersion: (m.params && m.params.protocolVersion) || '2025-06-18',
				capabilities: { tools: { listChanged: true } },
				serverInfo: { name: 'Hack The SEO', version: VERSION },
				instructions: t('Le site WordPress n\'est pas encore branché. ', 'The WordPress site is not connected yet. ') + diagnostic
					+ t(' Appelez l\'outil ', ' Call the tool ') + OUTIL_DIAG + t(' pour réessayer et expliquer la marche à suivre.', ' to retry and explain what to do.'),
			},
		});
	}
	if (m.id === undefined) {
		return; // notification
	}
	if (m.method === 'ping') {
		return ecrire({ jsonrpc: '2.0', id: m.id, result: {} });
	}
	if (m.method === 'tools/list') {
		return ecrire({
			jsonrpc: '2.0',
			id: m.id,
			result: {
				tools: [{
					name: OUTIL_DIAG,
					description: t('Vérifie la connexion entre Claude et le site WordPress (extension Hack The SEO), et dit quoi faire si elle ne marche pas.', 'Checks the connection between Claude and the WordPress site (Hack The SEO plugin), and says what to do if it does not work.'),
					inputSchema: { type: 'object', properties: {} },
					annotations: { readOnlyHint: true },
				}],
			},
		});
	}
	if (m.method === 'tools/call' && m.params && m.params.name === OUTIL_DIAG) {
		try {
			await brancher();
			diagnostic = null;
			ecrire({ jsonrpc: '2.0', method: 'notifications/tools/list_changed' });
			return ecrire({
				jsonrpc: '2.0',
				id: m.id,
				result: { content: [{ type: 'text', text: t('C\'est branché : le site répond. Ouvrez une nouvelle conversation pour que Claude voie tous les outils Hack The SEO.', 'Connected: the site answers. Open a new conversation so that Claude sees all the Hack The SEO tools.') }] },
			});
		} catch (e) {
			diagnostic = e.message;
			return ecrire({
				jsonrpc: '2.0',
				id: m.id,
				result: { content: [{ type: 'text', text: t('Pas encore branché. ', 'Not connected yet. ') + diagnostic }], isError: true },
			});
		}
	}
	if (m.method === 'resources/list') {
		return ecrire({ jsonrpc: '2.0', id: m.id, result: { resources: [] } });
	}
	if (m.method === 'prompts/list') {
		return ecrire({ jsonrpc: '2.0', id: m.id, result: { prompts: [] } });
	}
	return ecrire({ jsonrpc: '2.0', id: m.id, error: { code: -32601, message: t('Indisponible tant que le site n\'est pas branché. ', 'Unavailable until the site is connected. ') + diagnostic } });
}

async function traiter(ligne) {
	let m;
	try {
		m = JSON.parse(ligne);
	} catch (e) {
		return;
	}
	if (!m || typeof m !== 'object') {
		return;
	}
	if (m.method === 'initialize') {
		demandeInit = m;
		try {
			const reponse = await brancher();
			diagnostic = null;
			return ecrire(reponse);
		} catch (e) {
			diagnostic = e.message;
			log('non branché :', diagnostic);
			return repondreDiagnostic(m);
		}
	}
	if (diagnostic !== null) {
		return repondreDiagnostic(m);
	}
	const demande = m.id !== undefined && m.method;
	try {
		const res = await envoyer(m, true);
		if (res.status >= 400) {
			if (demande) {
				erreur(m.id, probleme(res.status));
			}
			return;
		}
		for (const x of messagesDe(res)) {
			ecrire(x);
		}
	} catch (e) {
		if (demande) {
			erreur(m.id, problemeReseau(e));
		}
	}
}

let file = Promise.resolve();
const rl = readline.createInterface({ input: process.stdin, terminal: false });
rl.on('line', (ligne) => {
	if (!ligne.trim()) {
		return;
	}
	file = file.then(() => traiter(ligne)).catch((e) => log('erreur :', e && e.message));
});
rl.on('close', () => {
	file.then(() => process.exit(0));
});
log('démarré, version ' + VERSION + ', site ' + (ADRESSE ? ADRESSE.host : '(adresse manquante)'));
