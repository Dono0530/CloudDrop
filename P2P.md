# Transfert direct

Ouvrir **P2P** dans la navigation ou aller sur `/p2p` en HTTPS. Après connexion, choisir un fichier local, créer le lien et le communiquer par un canal privé. Le destinataire peut rejoindre sans compte et voit le nom et la taille avant d’accepter. Il doit ensuite enregistrer le fichier. Un membre peut aussi le repartager depuis la mémoire du navigateur avec un nouveau lien.

- Garder les deux onglets ouverts. Arrêter coupe les connexions locales et demande la révocation du lien. Les fichiers déjà reçus restent chez les destinataires.
- Chaque lien autorise quatre demandes, y compris les tentatives interrompues. Il expire après 15 minutes ou 60 secondes sans présence de l’expéditeur. Les connexions déjà établies peuvent se terminer après expiration. Limites de trois liens actifs par compte et 64 pour l’instance.
- Le navigateur reçoit en mémoire jusqu’à 256 Mio, par blocs de 16 Kio sur un canal WebRTC fiable et ordonné. Chaque destinataire reçoit une copie depuis un expéditeur. Le débit sortant augmente avec le nombre de connexions. Pas de téléchargement multisource ni de reprise après fermeture.
- Quiconque possède le lien peut demander une copie. Les pairs peuvent voir leurs adresses IP respectives. Ne pas ouvrir un fichier inattendu. Les restrictions et quotas du stockage classique ne contrôlent pas le contenu échangé directement.

## Exploitation

Une seule instance PHP avec Apache et les règles de réécriture du projet suffit. Aucune migration SQL. PHP doit pouvoir créer un répertoire privé `p2p` sous `TEMP_DIR`, hors du répertoire web. Les descriptions de connexion (dont des IP), identifiants de propriétaire et empreintes des jetons y sont conservés et les entrées expirées sont purgées à la requête de signalisation suivante. Les noms et les octets du fichier voyagent sur le canal direct. Les réglages de désactivation des envois ou téléchargements bloquent la signalisation, sans couper les canaux déjà établis.

Par défaut, le navigateur contacte [Cloudflare STUN](https://developers.cloudflare.com/realtime/turn/) sur UDP 3478 pour découvrir son adresse publique. Définir la variable d’environnement PHP `CLOUDDROP_STUN` avec une URI `stun:` pour changer de service, ou une chaîne vide pour désactiver la découverte externe. Il n’y a pas de relais TURN. En cas de filtrage réseau, utiliser l’import classique.

## Tests

- `php tests/p2p.test.php` vérifie les droits, la signalisation, les limites et l’expiration.
- `node tests/p2p-browser.cjs` nécessite Playwright et Chromium (ou `CHROMIUM_PATH`), ainsi que PHP CLI (ou `PHP`). Le test simule la session et la page, utilise le stockage de signalisation PHP et de véritables connexions locales WebRTC sans STUN externe. Il compare chaque octet après deux réceptions simultanées puis un repartage.
