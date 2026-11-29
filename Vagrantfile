
require "json"

lab_network = JSON.parse(File.read(File.join(__dir__, "ansible/group_vars/all/lab-network.json")))["lab_network"]

Vagrant.configure("2") do |config|
  # One Debian 12 box published for both VirtualBox and VMware.
  config.vm.box = "bento/debian-12"
  config.vm.box_version = "202510.26.0"

  config.vm.provider "virtualbox" do |vb|
    vb.linked_clone = true
    vb.cpus = 1
  end

  # Start with: vagrant up --provider=vmware_desktop
  config.vm.provider "vmware_desktop" do |vmw|
    vmw.linked_clone = true
    vmw.vmx["numvcpus"] = "1"
    vmw.vmx["memsize"] = "768"
  end

  # The reference VM is optional; keep it off while the five-node HA stack runs.
  config.vm.define "baseline", autostart: false do |n|
    n.vm.hostname = "baseline"
    n.vm.network "private_network",
      ip: lab_network.dig("ips", "baseline"),
      auto_config: false
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end

  # Start the shared services VM first; web nodes depend on its DB, Redis, and NFS.
  config.vm.define "data" do |n|
    n.vm.hostname = "data"
    n.vm.network "private_network",
      ip: lab_network.dig("ips", "data"),
      auto_config: false
    n.vm.provider("virtualbox") { |vb| vb.memory = 512 }
    n.vm.provider "vmware_desktop" do |vmw|
      vmw.vmx["memsize"] = "512"
    end
  end

  config.vm.define "web1" do |n|
    n.vm.hostname = "web1"
    n.vm.network "private_network",
      ip: lab_network.dig("ips", "web1"),
      auto_config: false
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end

  config.vm.define "web2" do |n|
    n.vm.hostname = "web2"
    n.vm.network "private_network",
      ip: lab_network.dig("ips", "web2"),
      auto_config: false
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end

  config.vm.define "lb1" do |n|
    n.vm.hostname = "lb1"
    n.vm.network "private_network",
      ip: lab_network.dig("ips", "lb1"),
      auto_config: false
    n.vm.provider("virtualbox") { |vb| vb.memory = 384 }
    n.vm.provider "vmware_desktop" do |vmw|
      vmw.vmx["memsize"] = "384"
    end
  end

  config.vm.define "lb2" do |n|
    n.vm.hostname = "lb2"
    n.vm.network "private_network",
      ip: lab_network.dig("ips", "lb2"),
      auto_config: false
    n.vm.provider("virtualbox") { |vb| vb.memory = 384 }
    n.vm.provider "vmware_desktop" do |vmw|
      vmw.vmx["memsize"] = "384"
    end
  end

end
