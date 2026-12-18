/**
 * CodeRunner console (console.php): service status, the Agent figure of the selected course, course switcher.
 *
 * @module     local_coderunner_agent/console
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var getJson = function(url) {
        return fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}}).then(function(response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        });
    };

    var showServices = function(statusUrl) {
        var pills = document.querySelectorAll('.cra-console-status [data-service]');
        getJson(statusUrl).then(function(data) {
            (data.services || []).forEach(function(service) {
                var pill = document.querySelector('.cra-console-status [data-service="' + service.key + '"]');
                if (!pill) {
                    return;
                }
                pill.setAttribute('data-state', service.state);
                pill.setAttribute('title', service.detail);
                pill.querySelector('.cra-status-state').textContent = service.statelabel;
            });
            return null;
        }).catch(function() {
            pills.forEach(function(pill) {
                pill.setAttribute('data-state', 'error');
                pill.querySelector('.cra-status-state').textContent = '?';
            });
        });
    };

    var showAgentStats = function(proxyUrl, courseId) {
        var figures = document.querySelectorAll('[data-stat]');
        if (!figures.length || !courseId) {
            return;
        }
        var url = proxyUrl + '?endpoint=' + encodeURIComponent('/api/v1/analytics/overview') +
            '&course_id=' + encodeURIComponent(courseId);
        getJson(url).then(function(data) {
            figures.forEach(function(figure) {
                var value = data[figure.getAttribute('data-stat')];
                figure.querySelector('.cra-tile-number').textContent =
                    (value === null || value === undefined) ? '–' : value;
            });
            return null;
        }).catch(function() {
            return null;
        });
    };

    var setupCourseSwitch = function() {
        var form = document.querySelector('[data-region="cra-course-switch"]');
        if (!form) {
            return;
        }
        var button = form.querySelector('[data-region="cra-course-go"]');
        if (button) {
            button.hidden = true;
        }
        form.querySelector('select').addEventListener('change', function() {
            form.submit();
        });
    };

    return {
        init: function(config) {
            showServices(config.statusUrl);
            showAgentStats(config.proxyUrl, config.courseId);
            setupCourseSwitch();
        }
    };
});
