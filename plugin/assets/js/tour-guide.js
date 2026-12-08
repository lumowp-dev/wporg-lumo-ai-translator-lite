/**
 * Lumo AI Translator - Tour Guide JavaScript
 * Documentation modal and step-by-step navigation
 * 
 * @package Lumo_AI_Translator
 * @version 1.0.0
 */

(function() {
    'use strict';

    var currentStep = 0;
    var totalSteps = 7;

    // Initialize when DOM is ready
    document.addEventListener('DOMContentLoaded', function() {
        initTourGuide();
    });

    function initTourGuide() {
        // Bind documentation button
        var docsBtn = document.getElementById('lumo-open-tour');
        if (docsBtn) {
            docsBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                openTourGuide();
            });
        }
        
        // Also bind by class as fallback
        var docsBtnClass = document.querySelector('.lumo-btn-docs');
        if (docsBtnClass && docsBtnClass !== docsBtn) {
            docsBtnClass.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                openTourGuide();
            });
        }

        // Bind close button
        document.addEventListener('click', function(e) {
            if (e.target.closest('.lumo-tour-close')) {
                closeTourGuide();
            }
            if (e.target.classList.contains('lumo-tour-overlay')) {
                closeTourGuide();
            }
        });

        // Bind navigation
        document.addEventListener('click', function(e) {
            var navItem = e.target.closest('.lumo-tour-nav-item');
            if (navItem) {
                var step = parseInt(navItem.dataset.step);
                goToStep(step);
            }

            if (e.target.closest('.lumo-tour-btn-prev')) {
                prevStep();
            }

            if (e.target.closest('.lumo-tour-btn-next')) {
                nextStep();
            }
        });

        // Keyboard navigation
        document.addEventListener('keydown', function(e) {
            var overlay = document.querySelector('.lumo-tour-overlay');
            if (!overlay || !overlay.classList.contains('active')) return;

            if (e.key === 'Escape') {
                closeTourGuide();
            }
            if (e.key === 'ArrowRight') {
                nextStep();
            }
            if (e.key === 'ArrowLeft') {
                prevStep();
            }
        });
    }

    function openTourGuide() {
        var overlay = document.querySelector('.lumo-tour-overlay');
        if (overlay) {
            overlay.classList.add('active');
            document.body.style.overflow = 'hidden';
            goToStep(0);
        }
    }

    function closeTourGuide() {
        var overlay = document.querySelector('.lumo-tour-overlay');
        if (overlay) {
            overlay.classList.remove('active');
            document.body.style.overflow = '';
        }
    }

    function goToStep(step) {
        if (step < 0 || step >= totalSteps) return;

        currentStep = step;

        // Update nav items
        var navItems = document.querySelectorAll('.lumo-tour-nav-item');
        navItems.forEach(function(item, index) {
            item.classList.remove('active');
            if (index < step) {
                item.classList.add('completed');
            } else {
                item.classList.remove('completed');
            }
            if (index === step) {
                item.classList.add('active');
            }
        });

        // Update content
        var steps = document.querySelectorAll('.lumo-tour-step');
        steps.forEach(function(stepEl, index) {
            stepEl.classList.remove('active');
            if (index === step) {
                stepEl.classList.add('active');
            }
        });

        // Update progress dots
        var dots = document.querySelectorAll('.lumo-tour-progress-dot');
        dots.forEach(function(dot, index) {
            dot.classList.remove('active', 'completed');
            if (index === step) {
                dot.classList.add('active');
            } else if (index < step) {
                dot.classList.add('completed');
            }
        });

        // Update buttons
        var prevBtn = document.querySelector('.lumo-tour-btn-prev');
        var nextBtn = document.querySelector('.lumo-tour-btn-next');

        if (prevBtn) {
            prevBtn.style.visibility = step === 0 ? 'hidden' : 'visible';
        }

        if (nextBtn) {
            if (step === totalSteps - 1) {
                nextBtn.innerHTML = '<span class="dashicons dashicons-yes"></span> Finish';
            } else {
                nextBtn.innerHTML = 'Next <span class="dashicons dashicons-arrow-right-alt2"></span>';
            }
        }
    }

    function nextStep() {
        if (currentStep < totalSteps - 1) {
            goToStep(currentStep + 1);
        } else {
            closeTourGuide();
        }
    }

    function prevStep() {
        if (currentStep > 0) {
            goToStep(currentStep - 1);
        }
    }

    // Expose functions globally if needed
    window.LumoTourGuide = {
        open: openTourGuide,
        close: closeTourGuide,
        goToStep: goToStep
    };

})();
