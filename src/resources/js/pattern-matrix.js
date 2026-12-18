/**
 * Site7 Studio - Pattern Matrix Insertion JS
 * 
 * Injects an "Add Section" button into the Craft Matrix field UI.
 */
(function($) {
    console.log('[Site7 Studio] JS File Loaded');
    
    if (typeof Craft === 'undefined' || typeof Garnish === 'undefined') {
        console.warn('[Site7 Studio] Craft or Garnish is undefined');
        return;
    }

    const PatternInserter = Garnish.Base.extend({
        init: function() {
            // Poll for matrix fields to support PJAX page loads and slideouts
            this.pollInterval = setInterval($.proxy(this, 'pollForMatrixFields'), 500);
            this.pollForMatrixFields();
        },
        
        pollForMatrixFields: function() {
            const self = this;
            $('div.matrix, .nested-element-cards').each(function() {
                self.injectButton($(this));
            });
            
            // Inject global CSS once to hide default buttons. The site7-btn-group
            // is appended as a SIBLING of .buttons/.flex-inline (see injectButton()
            // below for why), so hiding "everything except site7-btn-group" can
            // simply hide all of .buttons/.flex-inline's own children.
            //
            // Uses the CHILD combinator (>) throughout, not the descendant
            // combinator ( ) - `.site7-matrix-override .buttons` (descendant)
            // matches a `.buttons` ANYWHERE inside a `.site7-matrix-override`
            // element, at any depth. Since the override class is added to the
            // site7Components field's own container (which CONTAINS every
            // block/entry inside it), a descendant-combinator rule also hid
            // the NATIVE add button of any Matrix-type field nested inside a
            // site7Components block (e.g. a "CTA Banner" block's own "CTA
            // Button" field lost its own "Add a button" control this way) -
            // same root-cause pattern as the injectButton() `.find()` bugs
            // above, just in CSS instead of JS. The child combinator only
            // matches `.buttons`/`.flex-inline` that are DIRECT children of
            // the site7-matrix-override element itself, never a nested
            // field's own.
            if (!this.cssInjected) {
                $('<style>.site7-matrix-override > .buttons > *, .site7-matrix-override > .flex-inline > * { display: none !important; } .site7-matrix-override > .site7-btn-group, .site7-matrix-override > .site7-add-block-btn { display: flex !important; }</style>').appendTo(document.head);
                this.cssInjected = true;
            }
        },

        injectButton: function($matrixContainer) {
            // Only inject once per field container. Scoped to DIRECT children
            // only - see the $btnContainer comment below for why an unscoped
            // descendant search (.find()) is wrong here, for the same reason.
            if ($matrixContainer.children('.site7-btn-group').length > 0) {
                return;
            }

            // Check against configured matrix field handle. Must be an EXACT
            // match against the field's own data-attribute, not a substring
            // match against ids/input names. Craft namespaces a nested field's
            // container id and input names with every ANCESTOR field's handle
            // as a path prefix - e.g. a "button" field nested inside a
            // site7Components block gets an id like
            // "fields-site7Components-entries-uid-...-fields-button" - so any
            // substring/`.includes()` check against those (as a previous
            // version of this code did, including an `input[name*="..."]`
            // check) matches EVERY Matrix-shaped field nested anywhere inside
            // a site7Components block, not just the top-level field itself.
            // That previously caused Add Section/Insert Pattern buttons to be
            // injected into e.g. a "CTA Banner" block's own "CTA Button" or
            // "Block Style" fields. `data-attribute` on the immediate `.field`
            // wrapper is set to that field's OWN handle only - "button"/
            // "blockStyle" for those nested fields, never "site7Components" -
            // so an exact match against it is reliable regardless of nesting
            // depth.
            //
            // No configured field (Setup not run, so matrixFieldId is empty)
            // means no injection at all - skipping the check instead turned
            // EVERY Matrix field on the page into Add Section/Insert Pattern.
            const configuredHandle = (window.site7Studio && window.site7Studio.matrixFieldHandle) || '';
            if (!configuredHandle) {
                return;
            }
            const $fieldParent = $matrixContainer.closest('.field');
            const fieldAttr = ($fieldParent.attr('data-attribute') || '').toLowerCase();

            if (fieldAttr !== configuredHandle.toLowerCase()) {
                return;
            }

            // A builder field (it takes Containers) keeps Craft's own add buttons and gets "Add from library"
            // (library-picker.js) instead of the old block browser (Site7 Engine docs/28)
            const matrixInput = $matrixContainer.data('matrix');
            if (matrixInput && matrixInput.entryTypesByHandle && matrixInput.entryTypesByHandle.builderContainer) {
                return;
            }

            // Wait until the button container is created in the DOM. Must be
            // a DIRECT CHILD of $matrixContainer - `.find()` (searches ALL
            // descendants at any depth, not just direct children) is wrong
            // here: a Matrix field nested inside one of THIS field's own
            // blocks/entries (e.g. a "CTA Banner" block's own "CTA Button"
            // field, itself a Matrix field) has its OWN `.buttons` div too.
            // Craft renders a field's blocks/entries list BEFORE its own
            // top-level `.buttons`, so when such a nested `.buttons` exists,
            // it appears EARLIER in DOM source order than this field's own -
            // `.find('.buttons').first()` then silently returns the WRONG,
            // nested one (document order, not nesting depth, decides
            // `.first()`), and the button group ends up inserted inside that
            // nested field instead of this one. Confirmed live: exactly this
            // caused a "CTA Banner" block's own "CTA Button" field to receive
            // Add Section/Insert Pattern buttons, even though the handle
            // check above had already correctly identified site7Components
            // (not "button") as the matched field - the handle check was
            // right, $btnContainer just resolved to the wrong element.
            let $btnContainer = $matrixContainer.children('.buttons').first();
            if ($btnContainer.length === 0) {
                $btnContainer = $matrixContainer.children('.flex-inline, .flex.flex-inline').first();
            }

            if ($btnContainer.length === 0) {
                return;
            }
            
            console.log('[Site7 Studio] Injecting buttons for: ', $matrixContainer.attr('id'));

            // Create buttons container
            const $btnGroup = $('<div class="site7-btn-group" style="display: flex; gap: 10px; margin-top: 10px; width: 100%;"></div>');

            // Create the "Add Section" button. Deliberately NOT
            // using Craft's "btn" class here. Craft's own Matrix/NestedElementManager
            // field JS finds its native add-entry button with a selector scoped to
            // the WHOLE .buttons container - e.g. classic MatrixInput does
            // `this.$addEntryBtn = this.$addEntryBtnContainer.find(".btn:not(.menubtn)")`
            // - which matches ANY .btn-classed element inside .buttons, not just
            // Craft's own button. Avoiding just Craft's "add" class (as a previous
            // version of this comment described) was not enough: these elements
            // still matched ".btn:not(.menubtn)" and so - depending on init timing -
            // could end up with Craft's native click/keydown/"activate" handlers
            // bound directly onto them in addition to our own, silently invoking
            // Craft's native single-entry-type instant-add action (e.g. creating an
            // unwanted "Gallery" block) whenever this button was clicked, regardless
            // of stopPropagation (that only stops bubbling to ancestors, not other
            // handlers bound to the same element). Dropping the "btn" class avoids
            // that match entirely; visual parity with Craft's button style is
            // replicated via inline styles below and site7-btn-group's own CSS.
            const $addBlockBtn = $('<div class="dashed icon site7-add-block-btn" style="flex: 1; justify-content: center; border: 1px dashed #5b32d5; border-radius: 4px; color: #5b32d5; cursor: pointer; padding: 12px; font-weight: bold; text-align: center;">Add Section</div>');

            $btnGroup.append($addBlockBtn);

            // Insert as a SIBLING of the buttons container, not a child of it - see
            // the comment above: staying out of .buttons entirely is what keeps
            // Craft's own field JS from ever being able to match these elements
            // with its .buttons-scoped "find the add button" selector.
            $btnContainer.after($btnGroup);

            $matrixContainer.addClass('site7-matrix-override');
            $matrixContainer.closest('.field').addClass('site7-matrix-override');

            // Bind clicks - stopPropagation() as defense in depth so this click
            // can never bubble into any handler Craft has delegated on the
            // shared .buttons container, on top of the fixes above.
            $addBlockBtn.on('click', $.proxy(function(e) { e.stopPropagation(); this.openPatternModal($matrixContainer, 'section', e); }, this));
        },

        openPatternModal: function($matrixContainer, defaultTab, e) {
            e.preventDefault();

            if (typeof window.Site7PatternBrowser === 'undefined') {
                Craft.cp.displayError('Site7 Browser component not loaded.');
                return;
            }

            new window.Site7PatternBrowser(defaultTab, $.proxy(function(handle, type, blockTypeHandle, blockTypeId) {
                if (handle && type) {
                    if (type === 'section') {
                        this.insertSection($matrixContainer, handle, blockTypeHandle, blockTypeId);
                    } else if (type === 'template') {
                        this.insertTemplate($matrixContainer, handle);
                    }
                }
            }, this));
        },

        // Resolves the createAttributes to pass to manager.createElement() for a
        // given target Entry Type. Craft's NestedElementManager represents this
        // two different ways depending on how many Entry Types the field allows:
        //  - Multiple Entry Types: settings.createAttributes is an ARRAY of
        //    {label, attributes} options (one per type), which is what backs the
        //    native "+" button's dropdown menu.
        //  - Exactly one Entry Type: settings.createAttributes is a single plain
        //    OBJECT ({typeId: N, ...}) - there's no dropdown, so Craft skips the
        //    array entirely. Code that only ever handled the array shape (as this
        //    did previously) silently fails every insert in this case, since the
        //    array-only loop is skipped and nothing is ever found.
        // Matching prefers the exact typeId (passed from the server, which knows
        // the real Entry Type id) over fuzzy label/handle string matching, which
        // only worked by coincidence when a Section's name happened to normalize
        // the same as its handle.
        resolveCreateAttributes: function(manager, searchHandle, typeId) {
            if (!manager || !manager.settings) {
                return null;
            }
            const createAttributes = manager.settings.createAttributes;
            if (!createAttributes) {
                return null;
            }

            if (!Array.isArray(createAttributes)) {
                // Only return this single allowed type when we can POSITIVELY confirm
                // it's the one the caller actually asked for - never just because we
                // couldn't prove otherwise. A field with exactly one allowed Entry
                // Type type-checks true against anything unless we're careful here,
                // which previously let this silently substitute the field's one
                // allowed type for whatever the caller actually requested.
                if (typeId != null) {
                    if (createAttributes.typeId == null) {
                        return null;
                    }
                    return Number(createAttributes.typeId) === Number(typeId) ? createAttributes : null;
                }
                const normalize = str => (str || '').toLowerCase().replace(/[^a-z0-9]/g, '');
                const normalizedSearch = normalize(searchHandle);
                const candidateHandle = normalize(createAttributes.typeHandle || createAttributes.type);
                return (candidateHandle && candidateHandle === normalizedSearch) ? createAttributes : null;
            }

            const normalize = str => (str || '').toLowerCase().replace(/[^a-z0-9]/g, '');
            const normalizedSearch = normalize(searchHandle);

            for (let i = 0; i < createAttributes.length; i++) {
                const attrObj = createAttributes[i];
                if (typeId != null && attrObj.attributes && Number(attrObj.attributes.typeId) === Number(typeId)) {
                    return attrObj.attributes;
                }
                const normalizedLabel = normalize(attrObj.label);
                if (normalizedLabel === normalizedSearch ||
                    normalize(attrObj.attributes?.typeHandle) === normalizedSearch ||
                    normalize(attrObj.attributes?.type) === normalizedSearch) {
                    return attrObj.attributes;
                }
            }
            return null;
        },

        insertSection: async function($matrixContainer, handle, blockTypeHandle, blockTypeId) {
            const searchHandle = blockTypeHandle || handle;
            const manager = $matrixContainer.data('nestedElementManager') || $matrixContainer.data('nested-element-manager');
            const matrixInstance = $matrixContainer.data('matrix');

            // If Craft 5 NestedElementManager
            if (manager) {
                const attributes = this.resolveCreateAttributes(manager, searchHandle, blockTypeId);
                if (attributes) {
                    manager.createElement(attributes);
                    Craft.cp.displayNotice('Section inserted.');
                    return;
                }
            }

            // If Craft 4 MatrixInput (also used by Craft 5 fields whose View Mode
            // is "Blocks" instead of "Cards" - those still render the classic
            // block editor, not NestedElementManager).
            if (matrixInstance) {
                // Prefer calling Craft's own addEntry(entryTypeHandle) instance
                // method directly over simulating a click on its native add
                // button. A previous version of this code instead did
                // `$addBtn.trigger('click').trigger('activate')`, which - because
                // it operates on the SAME DOM element Craft's own field JS binds
                // its native handlers to - was exactly what caused a real bug
                // (docs/44_CONTENT_BROWSER_MATRIX_INJECTION.md §11): any
                // accidental overlap between our injected UI and that same
                // button/selector could trigger Craft's native handler a second,
                // unwanted time. addEntry() is Craft's own public instance method
                // (it posts to the "matrix/create-entry" action itself) - calling
                // it directly never touches the DOM button at all, so there is
                // nothing left for our UI to collide with.
                if (typeof matrixInstance.addEntry === 'function' &&
                    matrixInstance.entryTypesByHandle &&
                    matrixInstance.entryTypesByHandle[searchHandle]) {
                    try {
                        await matrixInstance.addEntry(searchHandle);
                        Craft.cp.displayNotice('Section inserted.');
                    } catch (err) {
                        console.error('Failed to insert section:', err);
                        Craft.cp.displayError('Failed to insert section: ' + searchHandle);
                    }
                    return;
                }

                // Fallback for older Craft builds without a public addEntry()
                // method - simulates a click on the native button as before.
                let $addBtn = matrixInstance.$container.find(`.buttons .btn[data-type="${searchHandle}"]`);
                if ($addBtn.length === 0) {
                    // A field with exactly one allowed Entry Type renders a single
                    // add button with no data-type attribute at all (nothing to
                    // disambiguate) - only treat it as a match when it's genuinely
                    // the only button present, so we never guess wrong.
                    const $onlyButton = matrixInstance.$container.find('.buttons .btn.add');
                    if ($onlyButton.length === 1 && $onlyButton.attr('data-type') === undefined) {
                        $addBtn = $onlyButton;
                    }
                }
                if ($addBtn.length) {
                    $addBtn.trigger('click').trigger('activate');
                    Craft.cp.displayNotice('Section inserted.');
                    return;
                }
                // Do NOT fall through to a page-wide search below - a matrixInstance
                // was found but no button we can trust was, and searching the rest
                // of the page risks matching an unrelated element's identical
                // data-type and inserting the wrong content silently.
                Craft.cp.displayError('Matrix block type button/item not found for: ' + searchHandle);
                return;
            }

            // Fallback for any other Matrix UI shape - scoped to this field's own
            // container only, never the whole document. (A previous version of
            // this fallback searched the entire page for [data-type="..."], which
            // could match an unrelated element elsewhere and insert the wrong
            // content silently - see the bug report this comment accompanies.)
            const $addBtn = $matrixContainer.find(`.buttons [data-type="${searchHandle}"], .flex-inline [data-type="${searchHandle}"], .menu [data-type="${searchHandle}"]`);

            if ($addBtn.length) {
                $addBtn.trigger('click').trigger('activate');
                Craft.cp.displayNotice('Section inserted.');
            } else {
                Craft.cp.displayError('Matrix block type button/item not found for: ' + searchHandle);
            }
        },

        // Templates (docs/44 §15): the server duplicates the template page's
        // blocks into this page - with their content, or layout and styles only
        // for a detail page - the same way Craft's own paste does, and they're
        // rendered here exactly like pasted entries (MatrixInput.pasteEntries()).
        insertTemplate: async function($matrixContainer, handle) {
            const matrix = $matrixContainer.data('matrix');
            const manager = $matrixContainer.data('nestedElementManager') || $matrixContainer.data('nested-element-manager');
            if (!matrix && !manager) {
                Craft.cp.displayError('This field can’t take a template.');
                return;
            }

            try {
                // First make sure the page (and anything leading up to it) is a draft.
                if (matrix && matrix.elementEditor) {
                    await matrix.elementEditor.setFormValue(matrix.settings.baseInputName, '*');
                } else if (manager) {
                    await manager.markAsDirty();
                }

                const settings = matrix ? matrix.settings : manager.settings;
                const siteId = matrix ? settings.siteId : settings.ownerSiteId;
                let data;
                try {
                    ({data} = await Craft.sendActionRequest('POST', 'site7-studio/package-action/insert-template', {
                        data: {handle: handle, ownerId: settings.ownerId, fieldId: settings.fieldId, siteId: siteId},
                    }));
                } catch (e) {
                    Craft.cp.displayError((e && e.response && e.response.data && e.response.data.message) || 'Could not insert the template.');
                    return;
                }
                if (!data.newElements || !data.newElements.length) {
                    Craft.cp.displayError(data.message);
                    return;
                }

                if (matrix) {
                    const {data: rendered} = await Craft.sendActionRequest('POST', 'matrix/render-blocks', {
                        data: {entryIds: data.newElements.map(info => info.id), siteId: siteId, namespace: settings.namespace},
                    });
                    await (matrix.elementEditor ? matrix.elementEditor.pause() : Promise.resolve());
                    const $newEntries = $(rendered.blockHtml);
                    matrix.$entriesContainer.append($newEntries);
                    await Craft.appendHeadHtml(rendered.headHtml);
                    await Craft.appendBodyHtml(rendered.bodyHtml);
                    Craft.initUiElements($newEntries);
                    $newEntries.each((i, entry) => {
                        if (entry.nodeType !== 1) {
                            return;
                        }
                        const $entry = $(entry);
                        new Craft.MatrixInput.Entry(matrix, $entry);
                        matrix.trigger('entryAdded', {$entry});
                    });
                    if (matrix.entrySort) {
                        matrix.entrySort.addItems($newEntries);
                    }
                    if (matrix.entrySelect) {
                        matrix.entrySelect.addItems($newEntries);
                    }
                    matrix.updateAddEntryBtn();
                    if (matrix.elementEditor) {
                        matrix.elementEditor.resume();
                    }
                } else {
                    await manager.addElementCards(data.newElements);
                    if (typeof manager.updateSortOrder === 'function') {
                        await manager.updateSortOrder(data.newElements[0].id);
                    }
                }

                Craft.cp.displayNotice(data.message);
            } catch (err) {
                console.error('Site7: template insert failed', err);
                Craft.cp.displayError('Could not insert the template.');
            }
        },

        createBlocksSequentially: async function($matrixContainer, blocks) {
            if (blocks.length === 0) return;
            
            const manager = $matrixContainer.data('nestedElementManager') || $matrixContainer.data('nested-element-manager');
            const matrixInstance = $matrixContainer.data('matrix');

            if (manager) {
                for (const block of blocks) {
                    const attributes = this.resolveCreateAttributes(manager, block.type, block.typeId);
                    if (attributes) {
                        const createData = Object.assign({
                            elementType: manager.elementType,
                            ownerId: manager.settings.ownerId,
                            fieldId: manager.settings.fieldId,
                            siteId: manager.settings.ownerSiteId
                        }, attributes);

                        try {
                            const createResponse = await Craft.sendActionRequest("POST", "elements/create", { data: createData });
                            const element = createResponse && createResponse.data && createResponse.data.element;
                            if (element) {
                                // elements/create only creates a bare draft; field content must be
                                // applied via elements/save-draft, same as the native editor slideout does.
                                const saveData = {
                                    elementId: element.id,
                                    draftId: element.draftId,
                                    siteId: element.siteId,
                                    fields: block.fields
                                };
                                await Craft.sendActionRequest("POST", "elements/save-draft", { data: saveData });

                                await manager.addElementCard(element);
                                // Not awaited: markAsDirty() only flags the field's unsaved-changes
                                // indicator and its returned promise can hang indefinitely (observed
                                // under automated/backgrounded conditions), which would otherwise
                                // permanently stall this loop after the first block.
                                manager.markAsDirty();
                            }
                        } catch (err) {
                            console.error('Failed to create block:', err);
                        }
                    }
                }
                
                Craft.cp.displayNotice('Content inserted.');
                return;
            }

            const delay = ms => new Promise(res => setTimeout(res, ms));

            for (const block of blocks) {
                const searchHandle = block.type;

                // If Craft 4 MatrixInput - prefer calling addEntry() directly,
                // same reasoning as insertSection() above
                // (docs/44_CONTENT_BROWSER_MATRIX_INJECTION.md §11 and §14): this
                // also replaces the previous fixed 500ms delay-and-hope with an
                // actually-awaited completion signal, since addEntry()'s own
                // network round trip is awaited directly instead of guessed at.
                if (matrixInstance && typeof matrixInstance.addEntry === 'function' &&
                    matrixInstance.entryTypesByHandle && matrixInstance.entryTypesByHandle[searchHandle]) {
                    try {
                        await matrixInstance.addEntry(searchHandle);
                    } catch (err) {
                        console.error('Failed to create block:', err);
                    }
                    continue;
                }

                // Fallback for older Craft builds without a public addEntry()
                // method - simulates a click on the native button as before.
                if (matrixInstance) {
                    const $addBtn = matrixInstance.$container.find(`.buttons .btn[data-type="${searchHandle}"]`);
                    if ($addBtn.length) {
                        $addBtn.trigger('click').trigger('activate');
                        await delay(500);
                        continue;
                    }
                }

                // Fallback - scoped to this field's own container only, never the
                // whole document (see insertSection() above for why: an unscoped
                // [data-type="..."] search can match an unrelated element elsewhere
                // on the page and insert the wrong content silently).
                const $addBtn = $matrixContainer.find(`.buttons [data-type="${searchHandle}"], .flex-inline [data-type="${searchHandle}"], .menu [data-type="${searchHandle}"]`);

                if ($addBtn.length) {
                    $addBtn.trigger('click').trigger('activate');
                    await delay(500);
                } else {
                    console.warn('Matrix block type button not found for: ' + block.type);
                }
            }
            
            Craft.cp.displayNotice('Template inserted.');
        }
    });

    $(function() {
        new PatternInserter();
    });

})(jQuery);
