# CloudDrop — Essais du moteur d’envoi local

## Décision pour le pilote

Garder PHP, le disque local, le tunnel cloudflared et des morceaux de 8 Mio. Commencer avec deux requêtes partagées entre les fichiers. Le gain le plus solide concerne le nombre de contrôles des morceaux. Les essais ne démontrent pas un gain généralisable du débit Internet. Aucun service supplémentaire à exploiter.

## Mesures du 16 décembre 2026

Les essais utilisent un répertoire isolé sur le volume de données, PHP 8.4 CLI et des blocs aléatoires réutilisés. Aucun fichier utilisateur. Le banc reproduit les algorithmes V1 et V2 avec le chiffrement temporaire réel, le SHA-256, la synchronisation du contenu et les métadonnées. Il ne lance pas toute l’application. Les débits sont en Mio/s, à multiplier par 8,388608 pour obtenir des Mbit/s. Trois essais par ligne, médiane des débits puis médiane des latences p95 par morceau.

| Trajet et taille | V1 | V2 | p95 V1 → V2 en ms |
|---|---:|---:|---:|
| Écriture locale 100 Mio | 44,87 | 44,84 | 188 → 183 |
| Écriture locale 1 Gio | 33,82 | 34,66 | 582 → 572 |
| HTTP local 100 Mio, 2 requêtes | 31,13 | 38,35 | 901 → 419 |
| Réseau privé SSH 100 Mio, flux séquentiel | 8,82 | 8,87 | 1 781 → 1 696 |

Le transfert privé sans traitement applicatif via SSH sans compression atteint 9,31 Mio/s en médiane (8,40 / 9,31 / 9,71). Avec BENCH_STDIN=1 et 100 Mio de données synthétiques envoyées sur l’entrée standard après le signal ready, V1 atteint 8,82 / 8,55 / 8,87 et V2 8,47 / 8,87 / 8,89. La V2 utilise environ 95 % du débit de référence de ce trajet SSH. SSH refuse la redirection de ports. Aucun port public ouvert. Aucune préproduction isolée disponible via cloudflared. Ces valeurs ne permettent pas d’attribuer un ralentissement au tunnel.

Sur 1 Gio, les trois essais locaux donnent 33,82 / 34,84 / 32,53 en V1 et 35,03 / 34,66 / 33,80 en V2. Le pic mémoire PHP mesuré est de 18 Mio pour chacune des tailles. Le nombre de vérifications d’index passe de 8 383 à 382. Le test structurel de 12 800 index, soit le découpage de 100 Gio, effectue 38 398 vérifications sans écrire 100 Gio de contenu.

Le serveur HTTP de test utilise quatre processus sur la boucle locale et une session synthétique fixe par compte. Les trois essais à 8 Mio et deux requêtes varient de 27,76 à 41,29 en V1 et de 29,92 à 42,67 en V2. Un essai avec deux comptes de 100 Mio chacun donne 29,47 puis 28,85 en débit cumulé. La variabilité exclut une promesse de gain. Première série écartée car PHP renouvelait les identifiants de session artificiels.

| Taille V2 | 1 requête | 2 requêtes | 4 requêtes |
|---|---:|---:|---:|
| 4 Mio | 25,99 | 26,10 | 27,21 |
| 8 Mio | 31,27 | 28,91 | 27,55 |
| 12 Mio | 37,46 | 32,18 | 49,22 |

Un seul essai exploratoire par case. Quatre requêtes à 8 Mio portent le p95 à 1 709 ms contre 313 ms pour une seule. Le banc permet de dépasser le plafond courant par fichier à des fins de comparaison. Ne pas augmenter les limites du site sur cette base.

Le prototype Go est un exécutable de test local lancé par morceau, sans écoute réseau. Déchiffrement du dernier morceau avec PHP et comparaison octet par octet après chronométrage. Sur 1 Gio il donne 35,04 Mio/s contre 34,66 pour PHP V2. Cette comparaison ne mesure pas un service persistant et ne prouve aucune saturation PHP. Une variante avec un second fsync pour le fichier de contrôle tombe à 23,28 Mio/s. La version retenue synchronise les données chiffrées, puis publie le contrôle par renommage. Après perte du contrôle, la reprise redemande le morceau. Aucune garantie de persistance des renommages après coupure électrique.

## Contrat et retour arrière

Dans la configuration privée, définir UPLOAD_V2_USERS avec une liste d’identifiants entiers de comptes de test. Par défaut, la liste est vide. Aucune migration SQL. Ne pas changer CHUNK_SIZE pendant les reprises. Le navigateur crée un identifiant aléatoire de 256 bits. Le premier POST binaire sur upload_chunk.php initialise le transfert sous les verrous de réservation existants. Le serveur fixe le protocole et la taille de morceau. L’autorisation repose sur la session, le compte, les droits de dossier et le jeton CSRF. Les transferts antérieurs sans version restent en V1.

En réception V2, un doublon de même taille et empreinte est relu et vérifié sans réécriture. Une empreinte annoncée contradictoire donne 409, un corps incohérent 422. Le curseur progresse jusqu’au premier trou. Un dernier contrôle couvre aussi le préfixe. La transition vers la file reste protégée par le verrou du transfert. Le processus de finalisation vérifie les données et les droits avant publication.

upload_resume.php accepte protocol=2 dans le JSON et renvoie packed_chunks en Base64, une suite de couples index non signé de 4 octets en ordre réseau et SHA-256 brut de 32 octets. L’ancien format received_chunks reste disponible. La réponse de reprise indique expires_at. upload_progress.php et upload_cancel.php conservent leurs contrats. La fenêtre de reprise reste de 24 h. Pour revenir en arrière, vider UPLOAD_V2_USERS et conserver cette version du code jusqu’à la fin ou l’expiration des transferts engagés. Ne pas supprimer leurs métadonnées.

## Reproduction et limites

Dans un dossier privé vide hors racine web, copier CryptoManager.php, UploadStorage.php, upload-bench.php, upload-http-bench.php et run-upload-bench.sh. Utiliser Linux avec php84, OpenSSL, cURL, setsid et suffisamment de place. Pour le prototype uniquement, compiler upload-worker.go avec go build -o benchgo upload-worker.go.

```sh
for size in 100 1024; do
  for i in 1 2 3; do
    php84 upload-bench.php v1 "$size" 8
    php84 upload-bench.php v2 "$size" 8
  done
done
sh run-upload-bench.sh
php84 upload-bench.php go 1024 8
BENCH_SYNC_DIGEST=1 php84 upload-bench.php v2 1024 8
```

Le banc ne mesure ni Apache, ni SQL, ni la publication finale, ni le téléchargement. Il reste à valider sur une préproduction derrière le tunnel les clients réels, la régénération de session, plusieurs onglets et fichiers, les interruptions réseau, le retrait de droits, les réservations concurrentes, le disque plein, la purge, la double finalisation, la latence de navigation, la charge CPU et les entrées-sorties. Tester ensuite 10 et 100 Gio avec quotas et espace réservés, mesurer le délai jusqu’à disponibilité et comparer le SHA-256 après téléchargement. Le seuil de 80 % du débit sur le trajet public reste à vérifier.
