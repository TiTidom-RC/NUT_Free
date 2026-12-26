// Icône de statut du widget (core/template/{dashboard,mobile}/Nut_free.html) : vrai code du template, jetons remplacés
// comme le fait toHtml (valeurs échappées). Lancement, à la racine du dépôt : node tests/js/check_widget_status.js
'use strict'

const fs = require('fs')
const path = require('path')
const assert = require('assert')

const escapeHtml = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;')

// statut NUT => [classe de l'icône, couleur]
const cases = {
  'OL CHRG': ['techno techno-plug2', 'success'],
  'OB': ['techno techno-low2', 'warning'],
  'OB DISCHRG': ['techno techno-low2', 'warning'],
  'OB LB': ['techno techno-low2', 'danger'],
  'FSD OB LB': ['techno techno-low2', 'danger'],
  'OL DISCHRG': ['techno techno-plug2', 'success'],
  'DISCHRG': ['techno techno-low2', 'warning'],
  '': ['fa fa-times', 'danger'],
  "O'B \"x\"": ['fa fa-times', 'danger'],
}

let failures = 0
for (const version of ['dashboard', 'mobile']) {
  const template = fs.readFileSync(path.join(__dirname, '..', '..', 'core', 'template', version, 'Nut_free.html'), 'utf8')
  const start = template.indexOf('// Drapeaux NUT de ups.status')
  const end = template.indexOf('} catch (e)', start)
  assert.ok(start > -1 && end > start, version + ' : bloc du statut introuvable')
  const block = template.slice(start, end)
  for (const [status, [cls, color]] of Object.entries(cases)) {
    const code = block.replace(/#ups_status#/g, escapeHtml(status)).replace(/#ups_status_label#/g, escapeHtml('libellé ' + status))
    const iconUPS = {}
    try {
      new Function('iconUPS', code)(iconUPS)
      assert.match(iconUPS.innerHTML, new RegExp('class="' + cls + ' tooltips" style="font-size:1.1em;color:var\\(--al-' + color + '-color'))
    } catch (error) {
      failures++
      console.error(version + ' / ' + JSON.stringify(status) + ' : ' + error.message)
    }
  }
}

// Infobulle de l'icône de connexion : nom de l'onduleur utilisé (jeton préparé par toHtml, vide s'il n'est pas connu)
const names = { ' (ups1)': 'ups1', '': '', [" (l&#039;ups &quot;x&quot;)"]: 'nom échappé' }
for (const version of ['dashboard', 'mobile']) {
  const template = fs.readFileSync(path.join(__dirname, '..', '..', 'core', 'template', version, 'Nut_free.html'), 'utf8')
  const start = template.indexOf("const okIcon = '#cnx_mode#'")
  const end = template.indexOf('} catch (e)', start)
  assert.ok(start > -1 && end > start, version + ' : bloc de la connexion introuvable')
  for (const state of ['OK', 'KO']) {
    for (const token of Object.keys(names)) {
      const code = template.slice(start, end).replace(/#cnx_mode#/g, 'SSH').replace(/#cnx#/g, state).replace(/#cnx_ups#/g, token)
      const iconCnx = {}
      try {
        new Function('iconCnx', code)(iconCnx)
        assert.ok(iconCnx.innerHTML.includes('title="Connexion SSH ' + state + token + '"'), iconCnx.innerHTML)
      } catch (error) {
        failures++
        console.error(version + ' / ' + state + ' / ' + JSON.stringify(token) + ' : ' + error.message)
      }
    }
  }
}
if (failures > 0) {
  process.exit(1)
}
console.log('Statut du widget : ' + (Object.keys(cases).length * 2) + ' cas OK')
