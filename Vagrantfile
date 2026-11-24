Vagrant.configure("2") do |config|
  config.vm.box = "debian/bookworm64"
  config.vm.provider "virtualbox" do |vb|
    vb.linked_clone = true
    vb.cpus = 1
  end

  config.vm.define "baseline" do |n|
    n.vm.hostname = "baseline"
    n.vm.network "private_network", ip: "192.168.56.10"
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end
end