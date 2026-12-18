/**
 * Formie Rating Field JavaScript
 *
 * @author LindemannRock
 * @since 1.0.0
 */

// Wrap everything in an IIFE so top-level `const` helpers don't collide if the
// script ends up loaded twice (e.g. via both an asset bundle and getFrontEndJsModules()).
// `window.FormieRating` and `window.statisticsCharts` assignments still work fine inside.
(function () {

// Debug logger — set window.formieRatingDebug = true in DevTools to enable.
// Default-silent so the field's settings object isn't leaked on every front-end render.
const _log = (...args) => { if (window.formieRatingDebug) console.log('[FormieRating]', ...args); };
const _warn = (...args) => { if (window.formieRatingDebug) console.warn('[FormieRating]', ...args); };

_log('Script loaded! Window.Formie exists?', typeof window.Formie !== 'undefined');

// One shared handler per form. Removed fields can be collected independently.
const resetRatings = new WeakMap();
function handleFormReset(event) {
    const form = event.currentTarget;
    // Native reset is cancelable and fires before the browser restores defaults.
    requestAnimationFrame(() => {
        if (event.defaultPrevented) return;
        for (const control of form.elements) {
            resetRatings.get(control)?.();
        }
    });
}

// Define the FormieRating class in the global scope
window.FormieRating = class FormieRating {
        constructor(settings = {}) {
            _log('Constructor called with settings:', settings);

            this.$form = settings.$form;
            this.form = this.$form ? this.$form.form : null;
            this.$field = settings.$field;
            this.settings = settings.settings || {};
            
            // Initialize the rating field
            this.initializeField();
            

        }

        initializeField() {
            _log('initializeField called', this.$field);

            const selectElement = this.$field.querySelector('select[data-rating]');
            _log('Found select element:', selectElement);

            if (!selectElement) {
                _warn('No select element found with data-rating attribute in field:', this.$field);
                return;
            }

            if (selectElement.dataset.ratingInitialized) {
                _log('Skipping - already initialized');
                return;
            }

            try {
                this.createRatingInterface(selectElement);
                selectElement.dataset.ratingInitialized = 'true';
            } catch (error) {
                // Errors are always-on — they indicate a bug, not info noise
                console.error('[FormieRating] Error creating rating interface:', error);
            }
        }

        createRatingInterface(selectElement) {
            // Get configuration from data attributes and settings
            const ratingType = selectElement.dataset.rating || this.settings.ratingType || 'star';
            const ratingSize = selectElement.dataset.ratingSize || this.settings.ratingSize || 'medium';
            const showSelectedLabel = selectElement.dataset.ratingShowSelected === 'true' || this.settings.showSelectedLabel;
            const showEndpoints = selectElement.dataset.ratingShowEndpoints === 'true' || this.settings.showEndpointLabels;
            const startLabel = selectElement.dataset.ratingStartLabel || '';
            const endLabel = selectElement.dataset.ratingEndLabel || '';
            const singleSelection = selectElement.dataset.singleSelection === 'true' || this.settings.singleEmojiSelection;
            const customLabels = selectElement.dataset.customLabels ? JSON.parse(selectElement.dataset.customLabels) : {};
            const emojiMode = selectElement.dataset.emojiMode || 'system';

            // Create the visual rating container
            const container = document.createElement('div');
            container.className = `fui-rating-field fui-rating-${ratingType} fui-rating-size-${ratingSize}`;

            // Add emoji mode class to this specific container (not globally)
            if (ratingType === 'emoji' && emojiMode !== 'system') {
                container.classList.add(`fui-rating-emoji-${emojiMode}`);
            }

            // Store configuration for use in other methods
            container.dataset.singleSelection = singleSelection;
            container.dataset.customLabels = JSON.stringify(customLabels);

            // Add SVG gradient definition for half stars if this is a star rating
            if (ratingType === 'star') {
                const svgDefs = document.createElement('div');
                svgDefs.style.position = 'absolute';
                svgDefs.style.width = '0';
                svgDefs.style.height = '0';
                svgDefs.style.overflow = 'hidden';
                svgDefs.innerHTML = `
                    <svg width="0" height="0">
                        <defs>
                            <linearGradient id="half-star-gradient-${selectElement.id}">
                                <stop offset="50%" stop-color="#f59e0b"/>
                                <stop offset="50%" stop-color="#e5e7eb"/>
                            </linearGradient>
                        </defs>
                    </svg>
                `;
                container.appendChild(svgDefs);
            }
            
            // Create visual elements container
            const visualContainer = document.createElement('div');
            visualContainer.className = 'fui-rating-visual';
            
            // Get options from select
            const options = Array.from(selectElement.options).filter(opt => opt.value !== '');
            
            // Handle star ratings separately
            if (ratingType === 'star') {
                this.starLabel = selectElement.dataset.ratingStars || '{value} stars';
                const numericOptions = options
                    .map(option => ({ option, value: this.normalizeRatingValue(option.value) }))
                    .filter(item => item.value !== null);
                const zeroOption = numericOptions.find(item => item.value === 0);
                const positiveOptions = numericOptions.filter(item => item.value > 0);
                const configuredValues = new Set(numericOptions.map(item => item.value));

                // Zero is a real configured choice, but it must not look like a
                // filled star. Render it as a distinct numeric control.
                if (zeroOption) {
                    const zeroItem = this.createZeroStarItem(zeroOption.option.text);
                    visualContainer.appendChild(zeroItem);
                }

                // Keep absolute star positions even when the configured minimum
                // is above one. The select options remain the authority for which
                // of those positions can actually be chosen.
                const hasHalfValues = positiveOptions.some(item => !Number.isInteger(item.value));
                const maximumValue = positiveOptions.reduce(
                    (maximum, item) => Math.max(maximum, item.value),
                    0
                );
                const starIndices = Array.from(
                    { length: Math.ceil(maximumValue) },
                    (_, index) => index + 1
                );
                const isRTL = document.documentElement.dir === 'rtl' || document.body.dir === 'rtl';

                if (isRTL) {
                    starIndices.reverse();
                }

                starIndices.forEach((i) => {
                    const starItem = this.createStarItem(i);
                    const choices = [i - 0.5, i].filter(value => configuredValues.has(value));
                    if (!choices.length) {
                        starItem.classList.add('fui-rating-unavailable');
                        starItem.setAttribute('aria-hidden', 'true');
                    }

                    // Separate hit targets let native button activation (including
                    // Space) select the same value as a pointer on either half.
                    choices.forEach(value => {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'fui-rating-star-choice';
                        button.dataset.value = value;
                        button.setAttribute('role', 'radio');
                        button.setAttribute('aria-label', this.starLabel.replaceAll('{value}', value));
                        if (hasHalfValues) {
                            button.addEventListener('mousemove', () => {
                                if (!button.disabled) this.updateVisualState(container, value);
                            });
                        }
                        starItem.appendChild(button);
                    });

                    visualContainer.appendChild(starItem);
                });
            } else {
                // For emoji and NPS rating types, create one item per option
                const isRTL = document.documentElement.dir === 'rtl' || document.body.dir === 'rtl';
                
                // For RTL, reverse the order of elements for NPS and emoji
                const orderedOptions = (isRTL && (ratingType === 'nps' || ratingType === 'emoji')) ? [...options].reverse() : options;
                
                orderedOptions.forEach((option, index) => {
                    // Use the original index for emoji selection
                    const originalIndex = options.indexOf(option);
                    const ratingItem = this.createRatingItem(ratingType, option.value, option.text, originalIndex, options);
                    visualContainer.appendChild(ratingItem);
                });
            }
            
            container.appendChild(visualContainer);
            
            // Remove hover on mouse leave
            container.addEventListener('mouseleave', () => {
                const currentValue = this.normalizeRatingValue(selectElement.value);
                this.updateVisualState(container, currentValue);
            });
            
            // Add endpoint labels if enabled
            if (showEndpoints && (startLabel || endLabel)) {
                const endpointContainer = document.createElement('div');
                endpointContainer.className = 'fui-rating-endpoints';
                
                const isRTL = document.documentElement.dir === 'rtl' || document.body.dir === 'rtl';
                
                if (startLabel) {
                    const startSpan = document.createElement('span');
                    startSpan.className = 'fui-rating-start-label';
                    // Don't swap - keep original label
                    startSpan.textContent = startLabel;
                    endpointContainer.appendChild(startSpan);
                }
                
                if (endLabel) {
                    const endSpan = document.createElement('span');
                    endSpan.className = 'fui-rating-end-label';
                    // Don't swap - keep original label
                    endSpan.textContent = endLabel;
                    endpointContainer.appendChild(endSpan);
                }
                
                container.appendChild(endpointContainer);
            }
            
            // Add the selected label independently from the visual selection mode.
            if (showSelectedLabel) {
                const selectedLabel = document.createElement('div');
                selectedLabel.className = 'fui-rating-selected-label';
                container.appendChild(selectedLabel);
            }

            const radios = [...visualContainer.querySelectorAll('[role="radio"]')];
            radios.forEach(radio => {
                radio.disabled = selectElement.disabled;
                radio.addEventListener('click', () => {
                    this.selectRating(selectElement, radio.dataset.value, container);
                });
            });

            container.setAttribute('role', 'radiogroup');
            container.setAttribute('aria-label', selectElement.getAttribute('aria-label') || selectElement.dataset.ratingLabel || 'Rating');
            
            if (selectElement.required) container.setAttribute('aria-required', 'true');
            if (selectElement.disabled) container.setAttribute('aria-disabled', 'true');
            container.addEventListener('keydown', event => {
                if (!selectElement.disabled) this.handleKeyboardNavigation(event, selectElement, options, container);
            });

            this.syncSelection(selectElement, container);
            selectElement.parentNode.insertBefore(container, selectElement);
            selectElement.tabIndex = -1;
            resetRatings.set(selectElement, () => this.syncSelection(selectElement, container));
            selectElement.form?.addEventListener('reset', handleFormReset);

            // Native validation and Formie can still focus the named select.
            selectElement.addEventListener('focus', () => {
                container.querySelector('[tabindex="0"]')?.focus();
            });
        }

        normalizeRatingValue(value) {
            if (value === null || value === undefined || value === '') {
                return null;
            }

            const normalizedValue = parseFloat(value);

            return Number.isFinite(normalizedValue) ? normalizedValue : null;
        }

        createStarItem(value) {
            const item = document.createElement('div');
            item.className = 'fui-rating-item fui-rating-star-item';
            item.dataset.star = value;

            // Use two overlapping SVGs for half-star effect (like the working TypeScript version)
            item.innerHTML = `
                <div class="star-container" aria-hidden="true">
                    <svg class="star-background" width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M12 2L15.09 8.26L22 9.27L17 14.14L18.18 21.02L12 17.77L5.82 21.02L7 14.14L2 9.27L8.91 8.26L12 2Z"
                              stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <div class="star-fill">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M12 2L15.09 8.26L22 9.27L17 14.14L18.18 21.02L12 17.77L5.82 21.02L7 14.14L2 9.27L8.91 8.26L12 2Z"
                                  stroke="currentColor" stroke-width="2" fill="currentColor" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </div>
                </div>
            `;
            
            return item;
        }

        createZeroStarItem(label) {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'fui-rating-item fui-rating-zero-item';
            item.setAttribute('data-value', '0');
            item.setAttribute('role', 'radio');
            item.setAttribute('aria-label', label || '0');
            item.textContent = '0';

            return item;
        }

        createRatingItem(type, value, label, index, options) {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'fui-rating-item';
            item.setAttribute('data-value', value);
            item.setAttribute('role', 'radio');
            item.setAttribute('aria-label', label);

            // Calculate position percentage for color gradients (0-100)
            if (options && options.length > 1) {
                const minValue = parseFloat(options[0].value);
                const maxValue = parseFloat(options[options.length - 1].value);
                const currentValue = parseFloat(value);
                const percentage = ((currentValue - minValue) / (maxValue - minValue)) * 100;
                item.setAttribute('data-position', Math.round(percentage));
            }

            switch (type) {
                case 'star':
                    item.innerHTML = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>';
                    break;

                case 'emoji':
                    // Smart emoji selection based on range size
                    const emojis5 = ['😢', '😕', '😐', '😊', '😍'];
                    const emojis8 = ['😢', '😕', '😐', '😊', '😍', '🤩', '🥰', '😎'];
                    const emojis11 = ['😭', '😢', '😕', '😐', '😊', '😍', '🤩', '🥰', '😎', '🤗', '🥳'];

                    // Choose emoji set based on options count
                    let emojis;
                    if (options && options.length > 0) {
                        const count = options.length;
                        emojis = count <= 5 ? emojis5 : count <= 8 ? emojis8 : emojis11;

                        // Scale the index based on the range
                        const minValue = parseFloat(options[0].value);
                        const maxValue = parseFloat(options[options.length - 1].value);
                        const scaledIndex = Math.round((parseFloat(value) - minValue) / (maxValue - minValue) * (emojis.length - 1));
                        item.textContent = emojis[Math.min(Math.max(0, scaledIndex), emojis.length - 1)];
                    } else {
                        // Fallback
                        emojis = emojis11;
                        item.textContent = emojis[Math.min(index, emojis.length - 1)];
                    }
                    break;

                case 'nps':
                    item.textContent = value;
                    item.classList.add('fui-rating-nps-item');
                    break;
            }

            return item;
        }

        selectRating(selectElement, value, container) {
            if (selectElement.disabled) return;
            const normalized = this.normalizeRatingValue(value);
            const option = Array.from(selectElement.options)
                .find(item => this.normalizeRatingValue(item.value) === normalized);
            if (!option) return;

            const changed = selectElement.value !== option.value;
            selectElement.value = option.value;
            this.syncSelection(selectElement, container);
            container.querySelector('[tabindex="0"]')?.focus();
            if (changed) selectElement.dispatchEvent(new Event('change', { bubbles: true }));
        }

        syncSelection(selectElement, container) {
            const value = selectElement.value;
            const entry = value || Array.from(selectElement.options).find(option => option.value)?.value;
            container.querySelectorAll('[role="radio"]').forEach(radio => {
                radio.setAttribute('aria-checked', String(radio.dataset.value === value));
                radio.tabIndex = !selectElement.disabled && radio.dataset.value === entry ? 0 : -1;
            });

            const label = container.querySelector('.fui-rating-selected-label');
            if (label) label.textContent = value ? selectElement.options[selectElement.selectedIndex].text : '';
            this.updateVisualState(container, value);
        }

        updateVisualState(container, value) {
            const normalizedValue = this.normalizeRatingValue(value);
            const ratingType = container.classList.contains('fui-rating-emoji') ? 'emoji' : 
                              container.classList.contains('fui-rating-nps') ? 'nps' : 'star';

            container.querySelectorAll('.fui-rating-zero-item').forEach(item => {
                item.classList.toggle('fui-rating-selected', normalizedValue === 0);
            });

            if (ratingType === 'star') {
                container.querySelectorAll('.fui-rating-star-item').forEach(star => {
                    const starValue = Number(star.dataset.star);
                    const fillElement = star.querySelector('.star-fill');

                    if (!fillElement) return;

                    // Remove selected class first
                    star.classList.remove('fui-rating-selected');

                    if (normalizedValue > 0 && starValue <= Math.floor(normalizedValue)) {
                        // Full star
                        fillElement.style.clipPath = 'none';
                        fillElement.style.opacity = '1';
                        star.classList.add('fui-rating-selected');
                    } else if (normalizedValue > 0 && Math.abs((starValue - 0.5) - normalizedValue) < 0.001) {
                        // Half star - clip from right in RTL
                        const isRTL = document.documentElement.dir === 'rtl' || document.body.dir === 'rtl';
                        fillElement.style.clipPath = isRTL ? 'inset(0 0 0 50%)' : 'inset(0 50% 0 0)';
                        fillElement.style.opacity = '1';
                        star.classList.add('fui-rating-selected');
                    } else {
                        // Empty star
                        fillElement.style.opacity = '0';
                    }
                });
            } else {
                // Check if single selection mode is enabled (for emoji only)
                const singleSelection = container.dataset.singleSelection === 'true' && ratingType === 'emoji';

                container.querySelectorAll('.fui-rating-item').forEach(item => {
                    const itemValue = Number(item.dataset.value);
                    const selected = singleSelection ? itemValue === normalizedValue : itemValue <= normalizedValue;
                    item.classList.toggle('fui-rating-selected', normalizedValue !== null && selected);
                });
            }
        }

        handleKeyboardNavigation(event, selectElement, options, container) {
            // RTL affects presentation only. Navigate in configured option order.
            const index = options.findIndex(option => option.value === event.target.dataset.value);
            if (index < 0) return;
            let next;
            switch (event.key) {
                case 'ArrowLeft':
                case 'ArrowUp':
                    next = (index + options.length - 1) % options.length;
                    break;
                case 'ArrowRight':
                case 'ArrowDown':
                    next = (index + 1) % options.length;
                    break;
                case 'Home':
                    next = 0;
                    break;
                case 'End':
                    next = options.length - 1;
                    break;
                default:
                    return;
            }
            event.preventDefault();
            this.selectRating(selectElement, options[next].value, container);
        }

        onAfterSubmit() {
            // Clean up if needed after form submission
        }
    };

if (!customElements.get('lr-formie-rating')) {
    customElements.define('lr-formie-rating', class extends HTMLElement {
        connectedCallback() {
            requestAnimationFrame(() => {
                if (this.isConnected) {
                    new window.FormieRating({ $field: this, $form: this.closest('form') });
                }
            });
        }
    });
}

})();
