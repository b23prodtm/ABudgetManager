/**
 * CookieConsent v3.3.1 (vanilla-cookieconsent, MIT) — configuration du site.
 * Bibliothèque auto-hébergée : /vendor/cookieconsent-3.3.1/ (aucun CDN).
 *
 * Audit du code (main e25cf0e, 2026-12-28) :
 * - Aucun script d'analyse d'audience, aucune publicité, aucun réseau
 *   social, aucun iframe tiers, aucun localStorage/sessionStorage.
 * - CSS et polices locales.
 * - Cookies strictement nécessaires : session PHP (connexion) et jeton
 *   CSRF (httpOnly), plus le cookie de consentement « cc_cookie ».
 * - Seul contenu tiers : Chart.js chargé depuis jsDelivr sur la page
 *   Salaire. Il est bloqué (type="text/plain" data-category="external")
 *   tant que la catégorie « external » n'est pas acceptée ; aucun appel
 *   à jsDelivr n'a lieu avant l'accord.
 *
 * Le choix est conservé 182 jours (6 mois). Le lien permanent
 * « Gérer mes cookies » (data-cc="show-preferencesModal") rouvre les
 * préférences. Tout changement de la catégorie « external » recharge la
 * page : le retrait prend ainsi effet immédiatement (un script déjà
 * chargé ne peut pas être déchargé sans rechargement), et l'acceptation
 * affiche le graphique.
 */
(function (global) {
    'use strict';

    function reloadIfExternalChanged(changedCategories) {
        if (changedCategories && changedCategories.indexOf('external') !== -1 &&
                global.location && typeof global.location.reload === 'function') {
            global.location.reload();
        }
    }

    var config = {
        mode: 'opt-in',
        autoShow: true,
        manageScriptTags: true,
        cookie: {
            name: 'cc_cookie',
            path: '/',
            sameSite: 'Lax',
            expiresAfterDays: 182,
            // Secure uniquement en HTTPS : l'application peut aussi être
            // servie en HTTP sur le réseau local (balena, port 80), où un
            // cookie Secure ne serait jamais enregistré.
            secure: !!(global.location && global.location.protocol === 'https:')
        },
        guiOptions: {
            consentModal: {
                layout: 'cloud inline',
                position: 'bottom center',
                equalWeightButtons: true,
                flipButtons: false
            },
            preferencesModal: {
                layout: 'box',
                equalWeightButtons: true,
                flipButtons: false
            }
        },
        categories: {
            necessary: {
                enabled: true,
                readOnly: true
            },
            external: {
                enabled: false,
                readOnly: false
            }
        },
        onChange: function (param) {
            reloadIfExternalChanged(param && param.changedCategories);
        },
        language: {
            default: 'fr',
            translations: {
                fr: {
                    consentModal: {
                        title: 'Nous utilisons des cookies',
                        description: 'Nous utilisons des cookies strictement nécessaires au fonctionnement du site ' +
                            '(session de connexion et jeton de sécurité CSRF). ' +
                            'Avec votre accord, la page Salaire charge aussi la bibliothèque de graphiques Chart.js depuis le CDN jsDelivr. ' +
                            'Aucun contenu tiers n\'est chargé avant votre choix. ' +
                            'Votre choix est conservé 6 mois et modifiable à tout moment via le lien « Gérer mes cookies ».',
                        acceptAllBtn: 'Tout accepter',
                        acceptNecessaryBtn: 'Tout refuser',
                        showPreferencesBtn: 'Personnaliser'
                    },
                    preferencesModal: {
                        title: 'Gérer mes cookies',
                        acceptAllBtn: 'Tout accepter',
                        acceptNecessaryBtn: 'Tout refuser',
                        savePreferencesBtn: 'Enregistrer mes choix',
                        closeIconLabel: 'Fermer',
                        sections: [
                            {
                                title: 'Vos choix',
                                description: 'Vous pouvez accepter, refuser ou personnaliser les contenus non essentiels. ' +
                                    'Le retrait de votre accord est possible à tout moment via le lien permanent « Gérer mes cookies » en bas de page, ' +
                                    'et prend effet immédiatement.'
                            },
                            {
                                title: 'Cookies strictement nécessaires',
                                description: 'Indispensables au fonctionnement du site, ils ne peuvent pas être désactivés : ' +
                                    'session de connexion, jeton de sécurité CSRF (httpOnly) et cookie mémorisant votre choix de consentement (6 mois). ' +
                                    'Aucun cookie d\'analyse d\'audience, de publicité ou de réseau social n\'est utilisé sur ce site.',
                                linkedCategory: 'necessary'
                            },
                            {
                                title: 'Contenu externe (Chart.js via jsDelivr)',
                                description: 'La page Salaire affiche un graphique avec la bibliothèque Chart.js, chargée depuis le CDN jsDelivr (cdn.jsdelivr.net). ' +
                                    'Elle est bloquée tant que vous n\'avez pas accepté cette catégorie : aucun appel à jsDelivr n\'a lieu avant votre accord, ' +
                                    'et le reste de la page (tableau des salaires) fonctionne sans elle. ' +
                                    'Si vous retirez votre accord, le graphique cesse d\'être chargé dès le rechargement de la page.',
                                linkedCategory: 'external'
                            }
                        ]
                    }
                }
            }
        }
    };

    global.ABudgetCookieConsent = {
        config: config,
        reloadIfExternalChanged: reloadIfExternalChanged
    };

    if (global.CookieConsent && typeof global.CookieConsent.run === 'function') {
        global.CookieConsent.run(config);
    }
})(typeof window !== 'undefined' ? window : globalThis);
