<?php
// Compliance framework catalogues (Phase 1). Replaced with every release; a company's own answers live in tenant_control_status.
// These are working checklists written in plain words from the public structure of each framework. They are readiness aids, not the official
// texts: confirm wording and applicability against the source documents and with the company's DPO or counsel before relying on them.
//
// Control row: [ref, group, title, description, auto, [ISO 42001 control codes it relates to]]
//   auto = the live platform fact that can support the control (see app/Compliance.php facts()), or null when only people can evidence it.
// ISO/IEC 42001 is not listed here: it keeps its own register (iso_controls) and is shown beside these in the Compliance tab.
return [
    'frameworks' => [
        'nist-ai-rmf' => [
            'name' => 'NIST AI RMF 1.0', 'short' => 'AI RMF', 'kind' => 'AI risk',
            'about' => 'NIST Artificial Intelligence Risk Management Framework 1.0, at category level: Govern, Map, Measure, Manage.',
            'groups' => ['GOVERN' => 'Govern', 'MAP' => 'Map', 'MEASURE' => 'Measure', 'MANAGE' => 'Manage'],
        ],
        'nist-csf' => [
            'name' => 'NIST CSF 2.0', 'short' => 'CSF 2.0', 'kind' => 'Cybersecurity',
            'about' => 'NIST Cybersecurity Framework 2.0, at category level: Govern, Identify, Protect, Detect, Respond, Recover.',
            'groups' => ['GV' => 'Govern', 'ID' => 'Identify', 'PR' => 'Protect', 'DE' => 'Detect', 'RS' => 'Respond', 'RC' => 'Recover'],
        ],
        'npc' => [
            'name' => 'NPC / Data Privacy Act (PH)', 'short' => 'NPC', 'kind' => 'Privacy',
            'about' => 'A working readiness checklist for the Philippine Data Privacy Act of 2012 (RA 10173) and National Privacy Commission expectations. Not legal advice and not the statutory text.',
            'groups' => ['GOV' => 'Governance and accountability', 'PRI' => 'Privacy principles and rights', 'SEC' => 'Security measures', 'BRE' => 'Breach management', 'TP' => 'Third parties and sharing'],
        ],
    ],
    'controls' => [
        'nist-ai-rmf' => [
            ['GOVERN 1', 'GOVERN', 'Policies and processes', 'Policies, processes and practices for AI risk management are in place, transparent and applied.', 'policies', ['A.2-1', 'A.5-1']],
            ['GOVERN 2', 'GOVERN', 'Accountability', 'Roles, responsibilities and training give teams clear ownership of AI risk.', 'access', ['A.3-1']],
            ['GOVERN 3', 'GOVERN', 'Workforce diversity and accessibility', 'Diversity, equity, inclusion and accessibility are considered in AI risk work.', null, []],
            ['GOVERN 4', 'GOVERN', 'Risk culture', 'The organisation encourages critical thinking and a safety-first approach to AI.', null, ['A.8-1']],
            ['GOVERN 5', 'GOVERN', 'Engagement with affected parties', 'Feedback from people affected by AI is collected, considered and acted on.', 'requests', ['A.6-1']],
            ['GOVERN 6', 'GOVERN', 'Third-party AI', 'Policies address risks from third-party AI software, data and supply chain.', 'decisions', ['A.10-1', 'A.10-2']],
            ['MAP 1', 'MAP', 'Context', 'The purpose, setting and constraints of each AI use are understood and documented.', 'inventory', ['A.4-1']],
            ['MAP 2', 'MAP', 'Categorisation', 'AI systems are categorised (tasks, methods, data) so their risk can be assessed.', 'classification', ['A.7-1']],
            ['MAP 3', 'MAP', 'Capabilities, goals and benefits', 'Capabilities, intended use, goals, benefits and costs are understood.', null, ['A.6-1']],
            ['MAP 4', 'MAP', 'Components and third parties', 'Risks and benefits are mapped for all components, including third-party software and data.', 'inventory', ['A.4-1', 'A.10-1']],
            ['MAP 5', 'MAP', 'Impacts', 'Impacts on people, groups and the organisation are characterised.', 'classification', ['A.7-1']],
            ['MEASURE 1', 'MEASURE', 'Methods and metrics', 'Appropriate methods and metrics for AI risk are chosen and applied.', 'risk', ['A.5-1']],
            ['MEASURE 2', 'MEASURE', 'Trustworthiness evaluation', 'AI systems are evaluated for trustworthy characteristics such as safety, security and privacy.', null, ['A.5-1']],
            ['MEASURE 3', 'MEASURE', 'Tracking risk over time', 'Mechanisms track identified AI risks over time.', 'telemetry', ['A.9-1']],
            ['MEASURE 4', 'MEASURE', 'Feedback on measurement', 'Feedback on how well the measurement works is gathered and assessed.', null, []],
            ['MANAGE 1', 'MANAGE', 'Prioritise and respond', 'AI risks are prioritised, responded to and managed based on assessment.', 'risk_register', ['A.5-2']],
            ['MANAGE 2', 'MANAGE', 'Maximise benefit, reduce harm', 'Strategies to maximise benefit and minimise negative impact are planned and documented.', 'decisions', ['A.6-2']],
            ['MANAGE 3', 'MANAGE', 'Third-party risk', 'AI risks and benefits from third-party entities are managed.', 'decisions', ['A.10-1']],
            ['MANAGE 4', 'MANAGE', 'Treatment and monitoring', 'Risk treatments, response, recovery and communication plans are documented and monitored.', 'audit', ['A.5-2', 'A.9-2']],
        ],
        'nist-csf' => [
            ['GV.OC', 'GV', 'Organizational context', 'The mission, stakeholders and legal and regulatory requirements that shape cybersecurity risk are understood.', null, ['A.3-1']],
            ['GV.RM', 'GV', 'Risk management strategy', 'Risk appetite, tolerance and priorities are set and communicated.', 'risk', ['A.5-1']],
            ['GV.RR', 'GV', 'Roles and responsibilities', 'Cybersecurity roles, responsibilities and authorities are set and understood.', 'access', ['A.3-1']],
            ['GV.PO', 'GV', 'Policy', 'Cybersecurity policy is established, communicated and enforced.', 'policies', ['A.2-1']],
            ['GV.OV', 'GV', 'Oversight', 'Results of risk management are reviewed to adjust the strategy.', 'audit', []],
            ['GV.SC', 'GV', 'Supply chain risk', 'Supplier and third-party risks are identified, assessed and managed.', 'decisions', ['A.10-1']],
            ['ID.AM', 'ID', 'Asset management', 'Hardware, software, services and data are inventoried and prioritised.', 'coverage', ['A.4-1', 'A.9-1']],
            ['ID.RA', 'ID', 'Risk assessment', 'Risks to assets are identified, analysed and prioritised.', 'risk_register', ['A.5-1']],
            ['ID.IM', 'ID', 'Improvement', 'Improvements are identified from assessments, tests and incidents.', null, []],
            ['PR.AA', 'PR', 'Identity and access control', 'Access to assets is limited to authorised users and services.', 'access', []],
            ['PR.AT', 'PR', 'Awareness and training', 'Personnel are trained to do their cybersecurity tasks.', null, ['A.8-1']],
            ['PR.DS', 'PR', 'Data security', 'Data is protected in line with the risk strategy.', 'classification', ['A.7-1']],
            ['PR.PS', 'PR', 'Platform security', 'Hardware, software and services are managed (configuration, patching, end of support).', 'coverage', []],
            ['PR.IR', 'PR', 'Infrastructure resilience', 'Security architectures protect resilience of the technology infrastructure.', null, []],
            ['DE.CM', 'DE', 'Continuous monitoring', 'Assets are monitored to find anomalies and indicators of compromise.', 'telemetry', ['A.9-1']],
            ['DE.AE', 'DE', 'Adverse event analysis', 'Anomalies and potential adverse events are analysed to characterise them.', 'telemetry', []],
            ['RS.MA', 'RS', 'Incident management', 'Responses to detected incidents are managed.', null, ['A.9-2']],
            ['RS.AN', 'RS', 'Incident analysis', 'Investigations ensure effective response and support forensics and recovery.', 'audit', []],
            ['RS.CO', 'RS', 'Response reporting and communication', 'Response activities are coordinated with internal and external stakeholders.', null, []],
            ['RS.MI', 'RS', 'Incident mitigation', 'Activities prevent the expansion of an event and mitigate its effects.', null, ['A.6-2']],
            ['RC.RP', 'RC', 'Recovery plan execution', 'Restoration activities are performed to ensure operational availability.', null, []],
            ['RC.CO', 'RC', 'Recovery communication', 'Restoration activities are coordinated with internal and external parties.', null, []],
        ],
        'npc' => [
            ['NPC-GOV-1', 'GOV', 'Data protection officer designated', 'A data protection officer is designated and their contact details are available. Basis: accountability principle (DPA Sec. 21).', 'dpo', ['A.3-1']],
            ['NPC-GOV-2', 'GOV', 'Privacy management programme', 'A privacy manual or programme sets out policies, roles and review cycles for personal data.', 'policies', ['A.2-1']],
            ['NPC-GOV-3', 'GOV', 'Registration with the NPC', 'Where required, data processing systems and the DPO are registered with the NPC and kept current. Confirm applicability and the current rule with counsel.', 'registration', []],
            ['NPC-PRI-1', 'PRI', 'Personal data inventory for AI services', 'Each AI service is recorded with the personal data it may receive, the purpose and the owner.', 'privacy_inventory', ['A.4-1', 'A.7-1']],
            ['NPC-PRI-2', 'PRI', 'Privacy impact assessment', 'A privacy impact assessment is completed before new AI use that involves personal data.', 'pia', ['A.5-1']],
            ['NPC-PRI-3', 'PRI', 'Transparency, purpose and lawful basis', 'Privacy notice, legitimate purpose and lawful basis are recorded for AI uses of personal data. Basis: DPA Sec. 11 to 13.', null, ['A.8-1']],
            ['NPC-PRI-4', 'PRI', 'Data subject rights process', 'A process handles access, correction, erasure and objection requests within the required time.', 'requests', []],
            ['NPC-SEC-1', 'SEC', 'Organisational security measures', 'Roles, access control, training and accountability for staff handling personal data. Basis: DPA Sec. 20.', 'access', ['A.3-1']],
            ['NPC-SEC-2', 'SEC', 'Technical security measures', 'Monitoring, logging and protection of systems that process personal data.', 'telemetry', ['A.9-1']],
            ['NPC-SEC-3', 'SEC', 'Retention and disposal', 'Retention periods are set and personal data is disposed of securely when no longer needed.', 'retention', []],
            ['NPC-BRE-1', 'BRE', 'Breach response plan', 'A documented plan covers detection, containment, assessment and notification of personal data breaches, including the time limit for notifying the NPC.', null, ['A.9-2']],
            ['NPC-BRE-2', 'BRE', 'Breach register and annual report', 'Security incidents and breaches are recorded, and the periodic report to the NPC is prepared.', 'incidents', []],
            ['NPC-TP-1', 'TP', 'Processors and AI vendors', 'AI vendors that process personal data are under written data processing agreements.', 'processors', ['A.10-1', 'A.10-2']],
            ['NPC-TP-2', 'TP', 'Data sharing and cross-border transfer', 'Data sharing and transfers outside the Philippines are documented and covered by agreements.', 'transfers', ['A.10-2']],
        ],
    ],
];
