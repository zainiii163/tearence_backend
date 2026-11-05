<?php

/**
 * Departments a business can organise its team around, and the areas inside each one.
 * Owners choose, per team member, which departments and areas they can view or edit.
 */
return [
    'departments' => [
        'social_media' => ['label' => 'Social media', 'summary' => 'Brand presence and community on every social channel.', 'areas' => [
            'content_calendar' => 'Content calendar', 'channels' => 'Channel accounts (Instagram, X, LinkedIn, Reddit, Facebook, YouTube, TikTok)',
            'community' => 'Community and comments', 'campaign_reports' => 'Campaign reports',
        ]],
        'marketing' => ['label' => 'Marketing', 'summary' => 'Brand, campaigns, email and search visibility.', 'areas' => [
            'brand' => 'Brand guidelines', 'campaigns' => 'Campaigns', 'email_marketing' => 'Email marketing',
            'seo_content' => 'SEO and content', 'ad_budget' => 'Advertising budget', 'market_research' => 'Market research',
        ]],
        'operations' => ['label' => 'Operations', 'summary' => 'Day-to-day running of the business.', 'areas' => [
            'daily_ops' => 'Daily operations', 'logistics' => 'Suppliers and logistics', 'inventory' => 'Inventory',
            'quality' => 'Quality control', 'processes' => 'Process documents', 'projects' => 'Projects',
        ]],
        'sales' => ['label' => 'Sales', 'summary' => 'Leads, quotes, orders and targets.', 'areas' => [
            'leads' => 'Leads and pipeline', 'quotes' => 'Quotes and proposals', 'orders' => 'Orders',
            'targets' => 'Targets and commissions', 'customers' => 'Customers (CRM)', 'sales_reports' => 'Sales reports',
        ]],
        'finance' => ['label' => 'Accounting and finance', 'summary' => 'Money in, money out and reporting.', 'areas' => [
            'invoices' => 'Invoices', 'expenses' => 'Expenses', 'budgets' => 'Budgets', 'payables' => 'Accounts payable',
            'receivables' => 'Accounts receivable', 'tax' => 'Tax and VAT', 'financial_reports' => 'Financial reports',
        ]],
        'hr' => ['label' => 'Human resources', 'summary' => 'People, pay, leave and development.', 'areas' => [
            'employee_records' => 'Employee records', 'recruitment' => 'Recruitment', 'payroll' => 'Payroll', 'leave' => 'Leave days',
            'sick_leave' => 'Sick leave', 'performance' => 'Performance reviews', 'training' => 'Training', 'hr_policies' => 'Policies and contracts',
        ]],
        'it' => ['label' => 'IT', 'summary' => 'Systems, devices and security.', 'areas' => [
            'systems_access' => 'Systems and access', 'devices' => 'Devices and assets', 'it_support' => 'Support requests',
            'security' => 'Security', 'licences' => 'Software licences',
        ]],
        'customer_support' => ['label' => 'Customer support', 'summary' => 'Helping customers and keeping them happy.', 'areas' => [
            'tickets' => 'Tickets', 'complaints' => 'Complaints', 'refunds' => 'Refunds and returns',
            'scripts' => 'FAQs and reply scripts', 'feedback' => 'Customer feedback',
        ]],
        'legal' => ['label' => 'Legal and compliance', 'summary' => 'Contracts, licences and risk.', 'areas' => [
            'contracts' => 'Contracts', 'compliance' => 'Compliance and licences', 'legal_policies' => 'Company policies',
            'disputes' => 'Disputes', 'ip' => 'Intellectual property',
        ]],
        'procurement' => ['label' => 'Procurement', 'summary' => 'Buying what the business needs.', 'areas' => [
            'purchase_orders' => 'Purchase orders', 'supplier_contracts' => 'Supplier contracts',
            'supplier_quotes' => 'Supplier quotes', 'stock_requests' => 'Stock requests',
        ]],
        'product' => ['label' => 'Products and publishing', 'summary' => 'What the business sells or publishes.', 'areas' => [
            'catalogue' => 'Catalogue', 'pricing' => 'Pricing', 'publishing_schedule' => 'Publishing schedule', 'reviews' => 'Product reviews',
        ]],
        'administration' => ['label' => 'Administration and management', 'summary' => 'Leadership, planning and office running.', 'areas' => [
            'documents' => 'Company documents', 'meetings' => 'Meetings and minutes', 'strategy' => 'Strategy and goals', 'office' => 'Office management',
        ]],
    ],
];
