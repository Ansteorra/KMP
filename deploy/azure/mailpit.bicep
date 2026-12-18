// Standalone capture inbox. No KMP deployment, identity, or external SMTP ingress.
targetScope = 'resourceGroup'

param environmentName string
param appName string
param location string

@secure()
@description('Mailpit UI auth file contents, username:password.')
param uiAuth string

@secure()
@description('Separate send-only auth file contents, username:password.')
param sendAuth string

var storageName = 'mp${uniqueString(resourceGroup().id, appName)}'
var shareName = 'inbox'

resource environment 'Microsoft.App/managedEnvironments@2024-03-01' existing = {
  name: environmentName
}

// Isolate the SMB account key from all tenant, backup, and document storage.
resource storage 'Microsoft.Storage/storageAccounts@2023-05-01' = {
  name: storageName
  location: location
  kind: 'StorageV2'
  sku: { name: 'Standard_LRS' }
  properties: {
    allowBlobPublicAccess: false
    minimumTlsVersion: 'TLS1_2'
    supportsHttpsTrafficOnly: true
  }
}

resource files 'Microsoft.Storage/storageAccounts/fileServices@2023-05-01' existing = {
  parent: storage
  name: 'default'
}

resource inbox 'Microsoft.Storage/storageAccounts/fileServices/shares@2023-05-01' = {
  parent: files
  name: shareName
  properties: {
    shareQuota: 5
    enabledProtocols: 'SMB'
  }
}

resource mount 'Microsoft.App/managedEnvironments/storages@2024-03-01' = {
  parent: environment
  name: appName
  properties: {
    azureFile: {
      accountName: storage.name
      accountKey: storage.listKeys().keys[0].value
      shareName: inbox.name
      accessMode: 'ReadWrite'
    }
  }
}

resource mailpit 'Microsoft.App/containerApps@2025-01-01' = {
  name: appName
  location: location
  properties: {
    environmentId: environment.id
    configuration: {
      activeRevisionsMode: 'Single'
      secrets: [
        { name: 'inbox-login', value: uiAuth }
        { name: 'send-login', value: sendAuth }
      ]
      ingress: {
        external: true
        targetPort: 8025
        transport: 'http'
        allowInsecure: false
      }
    }
    template: {
      containers: [
        {
          name: 'mailpit'
          // Official axllent/mailpit v1.35.1
          image: 'docker.io/axllent/mailpit@sha256:1f1a10999bb1ff72519f4d2693b1e08d878dd90f3beeb6abb5ecf1889f960721'
          resources: {
            cpu: json('0.25')
            memory: '0.5Gi'
          }
          env: [
            { name: 'MP_UI_AUTH_FILE', value: '/auth/inbox' }
            { name: 'MP_SEND_API_AUTH_FILE', value: '/auth/send' }
            { name: 'MP_SMTP_BIND_ADDR', value: '127.0.0.1:1025' }
            { name: 'MP_DATABASE', value: '/data/mailpit.db' }
            { name: 'MP_DISABLE_WAL', value: 'true' }
            { name: 'MP_MAX_MESSAGES', value: '500' }
            { name: 'MP_MAX_AGE', value: '7d' }
            { name: 'MP_DISABLE_VERSION_CHECK', value: 'true' }
          ]
          volumeMounts: [
            { volumeName: 'auth', mountPath: '/auth' }
            { volumeName: 'data', mountPath: '/data' }
          ]
        }
      ]
      volumes: [
        {
          name: 'auth'
          storageType: 'Secret'
          secrets: [
            { secretRef: 'inbox-login', path: 'inbox' }
            { secretRef: 'send-login', path: 'send' }
          ]
        }
        {
          name: 'data'
          storageType: 'AzureFile'
          storageName: mount.name
          mountOptions: 'nobrl,dir_mode=0770,file_mode=0660,uid=0,gid=0'
        }
      ]
      scale: {
        minReplicas: 0
        maxReplicas: 1
        rules: [
          { name: 'http', http: { metadata: { concurrentRequests: '10' } } }
        ]
      }
    }
  }
}

output inboxUrl string = 'https://${mailpit.properties.configuration.ingress.fqdn}'
