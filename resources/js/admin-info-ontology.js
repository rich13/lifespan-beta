/**
 * Diagram of the live ontology. Nodes are span types; each curve is the set of
 * connection types allowed between that pair.
 */
$(function () {
    const $root = $('#admin-info-ontology');
    if (!$root.length || $root.data('diagramReady')) {
        return;
    }
    $root.data('diagramReady', 1);

    const $data = $('#admin-info-ontology-data');
    if (!$data.length) {
        return;
    }

    const graph = JSON.parse($data.text());
    const nodes = graph.nodes || [];
    const edges = graph.edges || [];
    const nodesById = {};
    nodes.forEach(function (node) {
        nodesById[node.id] = node;
    });

    $root.find('.admin-info-swatch').each(function () {
        $(this).css('background-color', $(this).attr('data-colour'));
    });

    const state = {
        nodeId: null,
        connectionType: '',
        unusedOnly: false,
    };

    let svg = null;
    if (!window.d3) {
        $('#admin-info-diagram').text('The diagram needs the drawing library to load. The table below still lists every relationship.');
    } else {
        svg = d3.select('#admin-info-diagram')
        .append('svg')
        .attr('role', 'img')
        .attr('aria-label', 'Diagram of span types and the connection types that link them');

    svg.append('defs').append('marker')
        .attr('id', 'ontology-arrow')
        .attr('viewBox', '0 -5 10 10')
        .attr('refX', 10)
        .attr('refY', 0)
        .attr('markerWidth', 6)
        .attr('markerHeight', 6)
        .attr('orient', 'auto')
        .append('path')
        .attr('d', 'M0,-5L10,0L0,5')
        .attr('fill', '#334155');
    }

    function formatCount(value) {
        return Number(value).toLocaleString('en-GB');
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function nodeRadius(node) {
        const count = Number(node.count) || 0;
        if (count === 0) {
            return 11;
        }
        // A gentle log scale so a populous type does not cover its neighbours.
        const scaled = 12 + Math.log10(count + 1) * 2;
        return Math.max(12, Math.min(20, scaled));
    }

    function labelPlacement(node) {
        const cos = Math.cos(node.angle);
        const sin = Math.sin(node.angle);
        if (cos > 0.45) {
            return { x: node.radius + 8, y: 4, anchor: 'start' };
        }
        if (cos < -0.45) {
            return { x: -(node.radius + 8), y: 4, anchor: 'end' };
        }
        return {
            x: 0,
            y: sin >= 0 ? node.radius + 16 : -(node.radius + 14),
            anchor: 'middle',
        };
    }

    function visibleEdges() {
        return edges.filter(function (edge) {
            if (state.unusedOnly && Number(edge.usage) > 0) {
                return false;
            }
            if (state.connectionType && edge.connection_type !== state.connectionType) {
                return false;
            }
            return true;
        });
    }

    function groupedEdges(list) {
        const groups = {};
        list.forEach(function (edge) {
            const key = edge.source + '|' + edge.target;
            if (!groups[key]) {
                groups[key] = {
                    source: edge.source,
                    target: edge.target,
                    edges: [],
                    usage: 0,
                };
            }
            groups[key].edges.push(edge);
            groups[key].usage += Number(edge.usage) || 0;
        });
        return Object.keys(groups).map(function (key) {
            return groups[key];
        });
    }

    function layout(width, height) {
        const cx = width / 2;
        const cy = height / 2;
        const radius = Math.max(150, Math.min(width, height) / 2 - 90);
        nodes.forEach(function (node, index) {
            const angle = (index / Math.max(nodes.length, 1)) * Math.PI * 2 - Math.PI / 2;
            node.x = cx + radius * Math.cos(angle);
            node.y = cy + radius * Math.sin(angle);
            node.angle = angle;
            node.radius = nodeRadius(node);
        });
        return { cx: cx, cy: cy, radius: radius };
    }

    function bend(source, target, cx, cy) {
        const mx = (source.x + target.x) / 2;
        const my = (source.y + target.y) / 2;
        const dx = target.x - source.x;
        const dy = target.y - source.y;
        const dist = Math.sqrt(dx * dx + dy * dy) || 1;
        const sign = source.id < target.id ? 1 : -1;
        return {
            x: mx + (-dy / dist) * 36 * sign + (cx - mx) * 0.12,
            y: my + (dx / dist) * 36 * sign + (cy - my) * 0.12,
        };
    }

    function trimPoint(from, toward, gap) {
        const dx = toward.x - from.x;
        const dy = toward.y - from.y;
        const dist = Math.sqrt(dx * dx + dy * dy) || 1;
        return {
            x: toward.x - (dx / dist) * gap,
            y: toward.y - (dy / dist) * gap,
        };
    }

    function edgePath(group, cx, cy) {
        const source = nodesById[group.source];
        const target = nodesById[group.target];
        if (!source || !target) {
            return '';
        }
        if (source.id === target.id) {
            const ox = Math.cos(source.angle) * 36;
            const oy = Math.sin(source.angle) * 36;
            return 'M ' + source.x + ' ' + source.y
                + ' C ' + (source.x + ox - oy) + ' ' + (source.y + oy + ox)
                + ', ' + (source.x + ox + oy) + ' ' + (source.y + oy - ox)
                + ', ' + source.x + ' ' + source.y;
        }
        const end = trimPoint(source, target, target.radius + 8);
        const control = bend(source, target, cx, cy);
        return 'M ' + source.x + ' ' + source.y + ' Q ' + control.x + ' ' + control.y + ' ' + end.x + ' ' + end.y;
    }

    function edgeTitle(group) {
        return group.edges.map(function (edge) {
            const source = nodesById[edge.source];
            const target = nodesById[edge.target];
            const usage = Number(edge.usage) > 0 ? formatCount(edge.usage) + ' in use' : 'none yet';
            return (source ? source.name : edge.source) + ' ' + edge.predicate + ' ' + (target ? target.name : edge.target) + ' (' + usage + ')';
        }).join('\n');
    }

    function incident(group) {
        return !state.nodeId || group.source === state.nodeId || group.target === state.nodeId;
    }

    function draw() {
        if (!svg) {
            return;
        }
        const host = document.getElementById('admin-info-diagram');
        const width = Math.max(host.clientWidth || 640, 640);
        const height = 680;
        svg.attr('width', width).attr('height', height);
        svg.selectAll('g.ontology-layer').remove();

        const placed = layout(width, height);
        const groups = groupedEdges(visibleEdges());
        const layer = svg.append('g').attr('class', 'ontology-layer');
        const showLabels = groups.filter(incident).length > 0
            && groups.filter(incident).length <= 8
            && (state.nodeId || state.connectionType);

        layer.selectAll('path.ontology-edge')
            .data(groups)
            .enter()
            .append('path')
            .attr('class', 'ontology-edge')
            .attr('d', function (group) {
                return edgePath(group, placed.cx, placed.cy);
            })
            .attr('fill', 'none')
            .attr('stroke', function (group) {
                if (group.edges.length === 1) {
                    const source = nodesById[group.source];
                    return source ? source.colour : '#475569';
                }
                return '#475569';
            })
            .attr('stroke-width', function (group) {
                return 1.2 + Math.min(group.edges.length, 4) * 0.7;
            })
            .attr('stroke-dasharray', function (group) {
                return group.usage === 0 ? '5 4' : null;
            })
            .attr('stroke-opacity', function (group) {
                if (state.nodeId && !incident(group)) {
                    return 0.05;
                }
                if (state.nodeId || state.connectionType) {
                    return 0.9;
                }
                return 0.35;
            })
            .attr('marker-end', 'url(#ontology-arrow)')
            .append('title')
            .text(edgeTitle);

        if (showLabels) {
            layer.selectAll('text.ontology-edge-label')
                .data(groups.filter(incident))
                .enter()
                .append('text')
                .attr('class', 'ontology-edge-label')
                .attr('x', function (group) {
                    const source = nodesById[group.source];
                    const target = nodesById[group.target];
                    if (!source || !target || source.id === target.id) {
                        return source ? source.x + Math.cos(source.angle) * 48 : 0;
                    }
                    return bend(source, target, placed.cx, placed.cy).x;
                })
                .attr('y', function (group) {
                    const source = nodesById[group.source];
                    const target = nodesById[group.target];
                    if (!source || !target || source.id === target.id) {
                        return source ? source.y + Math.sin(source.angle) * 48 : 0;
                    }
                    return bend(source, target, placed.cx, placed.cy).y;
                })
                .attr('text-anchor', 'middle')
                .text(function (group) {
                    if (group.edges.length === 1) {
                        return group.edges[0].predicate;
                    }
                    return group.edges.length + ' relationships';
                });
        }

        const nodeLayer = layer.selectAll('g.ontology-node')
            .data(nodes)
            .enter()
            .append('g')
            .attr('class', 'ontology-node')
            .attr('transform', function (node) {
                return 'translate(' + node.x + ',' + node.y + ')';
            })
            .style('cursor', 'pointer')
            .on('click', function (event, node) {
                event.stopPropagation();
                selectNode(state.nodeId === node.id ? null : node.id);
            });

        nodeLayer.append('circle')
            .attr('r', function (node) {
                return node.radius;
            })
            .attr('fill', function (node) {
                return node.colour;
            })
            .attr('fill-opacity', function (node) {
                if (!state.nodeId && !state.connectionType) {
                    return 0.92;
                }
                if (state.nodeId === node.id) {
                    return 1;
                }
                const touches = groups.some(function (group) {
                    return group.source === node.id || group.target === node.id;
                });
                return touches ? 0.92 : 0.2;
            })
            .attr('stroke', function (node) {
                return state.nodeId === node.id ? '#0f172a' : '#fff';
            })
            .attr('stroke-width', function (node) {
                return state.nodeId === node.id ? 3 : 1.5;
            });

        nodeLayer.append('text')
            .attr('class', 'ontology-node-label')
            .attr('x', function (node) {
                return labelPlacement(node).x;
            })
            .attr('y', function (node) {
                return labelPlacement(node).y;
            })
            .attr('text-anchor', function (node) {
                return labelPlacement(node).anchor;
            })
            .attr('dominant-baseline', 'middle')
            .text(function (node) {
                return node.name;
            });

        svg.on('click', function () {
            if (state.nodeId) {
                selectNode(null);
            }
        });
    }

    function relationshipLine(edge, mode) {
        const source = nodesById[edge.source];
        const target = nodesById[edge.target];
        const sourceName = source ? source.name : edge.source;
        const targetName = target ? target.name : edge.target;
        const usage = Number(edge.usage) > 0 ? formatCount(edge.usage) + ' in use' : 'none yet';
        const warning = edge.unexpected ? ' <span class="badge text-bg-warning">Outside the allowed types</span>' : '';
        let sentence = escapeHtml(sourceName) + ' ' + escapeHtml(edge.predicate) + ' ' + escapeHtml(targetName);
        if (mode === 'outgoing') {
            sentence = escapeHtml(edge.predicate) + ' ' + escapeHtml(targetName);
        } else if (mode === 'incoming') {
            sentence = escapeHtml(sourceName) + ' ' + escapeHtml(edge.predicate);
        }
        return '<li>' + sentence + ' <span class="text-muted">' + usage + '</span>' + warning + '</li>';
    }

    function renderDetail() {
        const $detail = $('#admin-info-ontology-detail');
        if (!state.nodeId && !state.connectionType) {
            $detail.html('<p class="text-muted mb-0">Select a span type or a connection type. The list names every relationship that touches it.</p>');
            return;
        }

        const list = visibleEdges().filter(function (edge) {
            if (!state.nodeId) {
                return true;
            }
            return edge.source === state.nodeId || edge.target === state.nodeId;
        });

        let html = '';
        if (state.nodeId && nodesById[state.nodeId]) {
            const node = nodesById[state.nodeId];
            html += '<h3 class="h6 mt-3">' + escapeHtml(node.name) + '</h3>';
            html += '<p class="small text-muted mb-2">' + formatCount(node.count) + ' spans</p>';
            if (node.description) {
                html += '<p class="small">' + escapeHtml(node.description) + '</p>';
            }
            const outgoing = list.filter(function (edge) {
                return edge.source === node.id && edge.target !== node.id;
            });
            const incoming = list.filter(function (edge) {
                return edge.target === node.id && edge.source !== node.id;
            });
            const loops = list.filter(function (edge) {
                return edge.source === node.id && edge.target === node.id;
            });
            html += '<h4 class="h6">Outgoing</h4>';
            html += outgoing.length
                ? '<ul class="admin-info-relation-list">' + outgoing.map(function (edge) { return relationshipLine(edge, 'outgoing'); }).join('') + '</ul>'
                : '<p class="small text-muted">None</p>';
            html += '<h4 class="h6">Incoming</h4>';
            html += incoming.length
                ? '<ul class="admin-info-relation-list">' + incoming.map(function (edge) { return relationshipLine(edge, 'incoming'); }).join('') + '</ul>'
                : '<p class="small text-muted">None</p>';
            if (loops.length) {
                html += '<h4 class="h6">To the same type</h4><ul class="admin-info-relation-list">'
                    + loops.map(function (edge) { return relationshipLine(edge, 'both'); }).join('')
                    + '</ul>';
            }
        } else if (state.connectionType) {
            html += '<h3 class="h6 mt-3">' + escapeHtml(list[0] ? list[0].predicate : state.connectionType) + '</h3>';
            html += list.length
                ? '<ul class="admin-info-relation-list">' + list.map(function (edge) { return relationshipLine(edge, 'both'); }).join('') + '</ul>'
                : '<p class="small text-muted">No relationships match.</p>';
        }

        $detail.html(html);
    }

    function selectNode(nodeId) {
        state.nodeId = nodeId;
        $root.find('.admin-info-node-button').each(function () {
            const selected = $(this).attr('data-node-id') === nodeId;
            $(this).toggleClass('active', selected).attr('aria-pressed', selected ? 'true' : 'false');
        });
        draw();
        renderDetail();
    }

    function bindControls() {
        $root.on('click', '.admin-info-ontology-type', function () {
            state.connectionType = $(this).attr('data-connection-type') || '';
            $root.find('.admin-info-ontology-type').removeClass('active').attr('aria-pressed', 'false');
            $(this).addClass('active').attr('aria-pressed', 'true');
            draw();
            renderDetail();
        });

        $root.on('click', '.admin-info-node-button', function () {
            const nodeId = $(this).attr('data-node-id');
            selectNode(state.nodeId === nodeId ? null : nodeId);
        });

        $('#ontology-unused-only').on('change', function () {
            state.unusedOnly = $(this).is(':checked');
            draw();
            renderDetail();
            filterTable();
        });

        $('#ontology-search').on('input', filterTable);

        $(window).on('resize', function () {
            draw();
        });
    }

    function filterTable() {
        const query = ($('#ontology-search').val() || '').toLowerCase().trim();
        $('#ontology-relationships tbody tr.ontology-edge-row').each(function () {
            const $row = $(this);
            const matchesQuery = query === '' || $row.text().toLowerCase().indexOf(query) !== -1;
            const matchesUnused = !state.unusedOnly || String($row.attr('data-usage')) === '0';
            $row.toggleClass('d-none', !(matchesQuery && matchesUnused));
        });
        $('#ontology-relationships tbody tr.ontology-group-row').each(function () {
            const $group = $(this);
            const visible = $group.nextUntil('.ontology-group-row').filter(':not(.d-none)').length > 0;
            $group.toggleClass('d-none', !visible);
        });
    }

    bindControls();
    draw();
});
