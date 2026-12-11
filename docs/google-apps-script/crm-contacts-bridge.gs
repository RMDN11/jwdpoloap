/**
 * Google Apps Script Web App Bridge for CRM Google Contacts Auto-Save
 *
 * Target account: hanrmdn11@gmail.com (single personal Gmail)
 *
 * Setup:
 * 1. Create a new Apps Script project at https://script.google.com under hanrmdn11@gmail.com.
 * 2. In "Services" (+), add "People API" (identifier: People).
 * 3. Replace BRIDGE_SECRET below with a strong random secret matching CRM Settings.
 * 4. Deploy -> New deployment -> Web app:
 *    - Execute as: Me (hanrmdn11@gmail.com)
 *    - Who has access: Anyone
 * 5. Copy the Web App URL (ends with /exec) into CRM Google Contacts settings.
 */

const BRIDGE_SECRET = 'REPLACE_WITH_STRONG_RANDOM_SECRET';

// Version 2: supports renaming an existing contact when the CRM sends forceLabel=true.
const BRIDGE_VERSION = 2;

/**
 * Handle POST requests from the PHP CRM client.
 *
 * @param {GoogleAppsScript.Events.DoPost} e
 * @return {GoogleAppsScript.Content.TextOutput}
 */
function doPost(e) {
  try {
    if (!e || !e.postData || !e.postData.contents) {
      return jsonResponse({ ok: false, error: 'Missing POST body' });
    }

    const payload = JSON.parse(e.postData.contents);
    if (!payload || typeof payload !== 'object') {
      return jsonResponse({ ok: false, error: 'Invalid JSON payload' });
    }

    if (!BRIDGE_SECRET || BRIDGE_SECRET === 'REPLACE_WITH_STRONG_RANDOM_SECRET') {
      return jsonResponse({ ok: false, error: 'BRIDGE_SECRET is not configured in Apps Script' });
    }

    if (String(payload.secret || '') !== BRIDGE_SECRET) {
      return jsonResponse({ ok: false, error: 'Unauthorized' });
    }

    const action = String(payload.action || '');
    if (action === 'ping') {
      People.ContactGroups.list({ pageSize: 1 });
      return jsonResponse({ ok: true, status: 'pong', bridgeVersion: BRIDGE_VERSION });
    }

    if (action === 'upsert_contact') {
      return jsonResponse(upsertContact(payload));
    }

    return jsonResponse({ ok: false, error: 'Unknown action: ' + action });
  } catch (err) {
    const message = err && err.message ? err.message : String(err);
    return jsonResponse({ ok: false, error: message });
  }
}

/**
 * Search for an existing contact by phone variants or create a new one in the target group.
 *
 * @param {Object} payload
 * @return {Object}
 */
function upsertContact(payload) {
  const rawPhonePlus = String(payload.phonePlus || payload.nowa || '').trim();
  const label = String(payload.label || '').trim();
  const note = String(payload.note || '').trim();
  const groupName = String(payload.groupName || 'CRM Prospek').trim() || 'CRM Prospek';

  const normalizedDigits = normalizePhoneDigits(rawPhonePlus);
  if (!normalizedDigits || !label) {
    return { ok: false, error: 'Missing required phonePlus or label' };
  }

  const phonePlus = '+' + normalizedDigits;
  const forceLabel = payload.forceLabel === true || String(payload.forceLabel || '') === 'true';
  const existingResourceName = findExistingContactByPhone(normalizedDigits);
  if (existingResourceName) {
    // Manual save from the CRM: make the Google contact name follow the chosen label.
    if (forceLabel) {
      const renamed = renameContact(existingResourceName, label);
      return {
        ok: true,
        status: renamed ? 'updated' : 'already_exists',
        resourceName: existingResourceName,
        bridgeVersion: BRIDGE_VERSION,
      };
    }

    return {
      ok: true,
      status: 'already_exists',
      resourceName: existingResourceName,
      bridgeVersion: BRIDGE_VERSION,
    };
  }

  const groupResourceName = ensureContactGroup(groupName);
  const contactResource = {
    names: [{ givenName: label }],
    phoneNumbers: [{ value: phonePlus, type: 'mobile' }],
  };

  if (note) {
    contactResource.biographies = [{ value: note, contentType: 'TEXT_PLAIN' }];
  }

  if (groupResourceName) {
    contactResource.memberships = [
      {
        contactGroupMembership: {
          contactGroupResourceName: groupResourceName,
        },
      },
    ];
  }

  const created = People.People.createContact(contactResource);
  return {
    ok: true,
    status: 'created',
    resourceName: created && created.resourceName ? created.resourceName : '',
    bridgeVersion: BRIDGE_VERSION,
  };
}

/**
 * Rename an existing contact to the given label. Returns true when the name was changed.
 *
 * @param {string} resourceName
 * @param {string} label
 * @return {boolean}
 */
function renameContact(resourceName, label) {
  const person = People.People.get(resourceName, { personFields: 'names,metadata' });
  if (!person || !person.etag) {
    return false;
  }

  const current = Array.isArray(person.names) && person.names.length > 0 ? person.names[0] : null;
  const currentName = current ? String(current.displayName || current.givenName || '').trim() : '';
  if (currentName === label) {
    return false;
  }

  People.People.updateContact(
    {
      etag: person.etag,
      names: [{ givenName: label }],
    },
    resourceName,
    { updatePersonFields: 'names' }
  );

  return true;
}

/**
 * Search Google Contacts across +62..., 62..., and 0... variants.
 *
 * @param {string} normalizedDigits
 * @return {string}
 */
function findExistingContactByPhone(normalizedDigits) {
  const variants = buildPhoneSearchVariants(normalizedDigits);

  for (let i = 0; i < variants.length; i++) {
    const res = People.People.searchContacts({
      query: variants[i],
      readMask: 'names,phoneNumbers',
    });

    const results = res && Array.isArray(res.results) ? res.results : [];
    for (let j = 0; j < results.length; j++) {
      const person = results[j] && results[j].person ? results[j].person : null;
      if (!person || !Array.isArray(person.phoneNumbers)) {
        continue;
      }

      for (let k = 0; k < person.phoneNumbers.length; k++) {
        const pn = person.phoneNumbers[k];
        const candidate = normalizePhoneDigits(pn.canonicalForm || pn.value || '');
        if (candidate && candidate === normalizedDigits) {
          return person.resourceName || '';
        }
      }
    }
  }

  return '';
}

/**
 * Find or create a Google Contact Group by name and return its resourceName.
 *
 * @param {string} groupName
 * @return {string}
 */
function ensureContactGroup(groupName) {
  const listRes = People.ContactGroups.list({ pageSize: 200 });
  const groups = listRes && Array.isArray(listRes.contactGroups) ? listRes.contactGroups : [];

  for (let i = 0; i < groups.length; i++) {
    const group = groups[i];
    if (group && (group.name === groupName || group.formattedName === groupName)) {
      return group.resourceName || '';
    }
  }

  const created = People.ContactGroups.create({
    contactGroup: {
      name: groupName,
    },
  });

  return created && created.resourceName ? created.resourceName : '';
}

/**
 * Build +62..., 62..., and 0... search variants for a normalized 62... number.
 *
 * @param {string} normalizedDigits
 * @return {string[]}
 */
function buildPhoneSearchVariants(normalizedDigits) {
  const variants = ['+' + normalizedDigits, normalizedDigits];
  if (normalizedDigits.indexOf('62') === 0) {
    variants.push('0' + normalizedDigits.slice(2));
  }
  return variants;
}

/**
 * Normalize a phone string into 62... digits.
 *
 * @param {string} raw
 * @return {string}
 */
function normalizePhoneDigits(raw) {
  let digits = String(raw || '').replace(/\D+/g, '');
  if (!digits) {
    return '';
  }
  if (digits.indexOf('620') === 0) {
    digits = '62' + digits.slice(3);
  } else if (digits.indexOf('0') === 0) {
    digits = '62' + digits.slice(1);
  }
  return digits;
}

/**
 * Return a JSON TextOutput response.
 *
 * @param {Object} data
 * @return {GoogleAppsScript.Content.TextOutput}
 */
function jsonResponse(data) {
  return ContentService
    .createTextOutput(JSON.stringify(data))
    .setMimeType(ContentService.MimeType.JSON);
}
